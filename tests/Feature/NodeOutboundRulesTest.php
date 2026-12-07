<?php

namespace Tests\Feature;

use App\Enums\NodeProtocol;
use App\Models\Node;
use App\Models\OutboundRuleSet;
use App\Models\SiteOutboundSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NodeOutboundRulesTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_rules_reach_all_vps_and_node_rules_only_reach_that_node(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);
        $vps = $this->makeVps();
        $node = $this->makeNode(['is_active' => true], $vps);
        $sibling = $this->makeNode(['is_active' => true, 'protocol' => NodeProtocol::AnyTls], $vps);
        $other = $this->makeNode(['is_active' => true, 'protocol' => NodeProtocol::Tuic], $this->makeVps(['public_address' => 'other.example.com']));
        $etag = $this->config($node)->assertOk()->assertJsonMissingPath('outbound_rules')->headers->get('ETag');
        $page = route('vps.outbound-rules.edit');
        $update = route('vps.outbound-rules.update');
        $this->get(route('vps.index'))->assertOk()->assertSee($page);
        $this->get($page)->assertOk()->assertSee('全局规则（JSON）');
        $this->put($update, ['outbound_rules' => '[{"port":25,"action":"reject"}]'])->assertRedirect($page);
        $global = ['action' => 'reject', 'port' => [25]];
        $local = ['action' => 'reject', 'domain_suffix' => ['google.com']];
        $this->put(route('nodes.update', $node), [...$this->nodeData($node), 'outbound_rules' => '[{"domain_suffix":["Google.com","google.com"],"action":"reject"}]'])
            ->assertRedirect(route('nodes.edit', $node));
        $this->get(route('nodes.edit', $node))->assertOk()->assertSee('google.com');

        $this->config($node, ['If-None-Match' => $etag])->assertConflict();
        $capability = ['X-Nanmonee-Egress-Protocol' => 'nanmonee-egress-v1'];
        $next = $this->config($node, ['If-None-Match' => $etag, ...$capability])->assertOk()
            ->assertJsonPath('outbound_rules', [$global, $local])->headers->get('ETag');
        $this->config($node, ['If-None-Match' => $next, ...$capability])->assertStatus(304);
        foreach ([$sibling, $other] as $otherNode) {
            $this->config($otherNode, $capability)->assertOk()->assertJsonPath('outbound_rules', [$global]);
        }
        $this->put(route('nodes.update', $node), $this->nodeData($node))->assertRedirect();
        $this->assertSame([$local], $node->fresh()->outbound_rules);
        $this->assertDatabaseCount('node_operations', 1);
        $this->get(route('operations.index', ['type' => 'outbound']))->assertOk()->assertSee('出站规则');
        $this->assertDatabaseHas('site_outbound_setting_operations', ['actor_id' => $admin->id, 'action' => 'updated']);

        $this->put(route('nodes.update', $node), [...$this->nodeData($node), 'outbound_rules' => '[]'])->assertRedirect();
        $this->config($node, $capability)->assertOk()->assertJsonPath('outbound_rules', [$global]);
        $this->put($update, ['outbound_rules' => null])->assertRedirect($page);
        $this->config($node)->assertOk()->assertJsonMissingPath('outbound_rules')->assertHeader('ETag', $etag);
    }

    #[DataProvider('invalidRules')]
    public function test_invalid_rules_leave_both_scopes_untouched(mixed $rules): void
    {
        $this->signIn(User::factory()->admin()->create());
        $node = $this->makeNode();
        $this->put(route('vps.outbound-rules.update'), ['outbound_rules' => $rules])->assertSessionHasErrors('outbound_rules');
        $this->put(route('nodes.update', $node), [...$this->nodeData($node), 'outbound_rules' => $rules])->assertSessionHasErrors('outbound_rules');
        $this->assertSame([], SiteOutboundSetting::findOrFail(1)->outbound_rules);
        $this->assertNull($node->fresh()->outbound_rules);
        $this->assertDatabaseCount('site_outbound_setting_operations', 0);
        $this->assertDatabaseCount('node_operations', 0);
    }

    public static function invalidRules(): array
    {
        return [
            ['not json'], ['{}'], [['port' => 25]], ['[null]'], ['[{"action":"reject"}]'],
            ['[{"port":65536,"action":"reject"}]'], ['[{"port":0,"action":"reject"}]'],
            ['[{"port":"25","action":"reject"}]'], ['[{"port":[],"action":"reject"}]'],
            ['[{"domain":"https://google.com","action":"reject"}]'], ['[{"domain_suffix":".com","action":"reject"}]'],
            ['[{"port":25,"action":"route"}]'], ['[{"port":25,"invert":true,"action":"reject"}]'],
        ];
    }

    public function test_egress_settings_are_admin_only(): void
    {
        $this->signIn(User::factory()->create());
        $node = $this->makeNode();
        $this->get(route('vps.outbound-rules.edit'))->assertForbidden();
        $this->put(route('vps.outbound-rules.update'), ['outbound_rules' => '[]'])->assertForbidden();
        $this->put(route('nodes.update', $node), [...$this->nodeData($node), 'outbound_rules' => '[]'])->assertForbidden();
    }

    public function test_extended_egress_requires_capability_and_keeps_the_listener_port(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $node = $this->makeNode(['port' => 30443, 'is_active' => true]);
        $rules = [['action' => 'reject', 'ip_cidr' => ['127.0.0.0/8', '::1/128']]];
        $this->put(route('nodes.update', $node), [
            ...$this->nodeData($node), 'connect_port' => 443,
            'outbound_rules' => json_encode($rules, JSON_THROW_ON_ERROR),
        ])->assertRedirect(route('nodes.edit', $node));
        $capability = ['X-Nanmonee-Egress-Protocol' => 'nanmonee-egress-v1'];
        $this->config($node, $capability)->assertConflict();
        $this->config($node, [...$capability, 'X-Nanmonee-Extended-Egress-Protocol' => 'nanmonee-egress-v2'])
            ->assertOk()->assertJsonPath('server_port', 30443)->assertJsonMissingPath('warp')
            ->assertJsonPath('outbound_rules', $rules);
        $this->assertSame(443, $node->fresh()->connectionPort());
    }

    public function test_native_warp_config_and_custom_route_rules_sync_and_redact_secrets(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);
        $node = $this->makeNode(['port' => 30443, 'is_active' => true]);

        $privateKey = base64_encode(str_repeat("\x11", 32));
        $peerPublicKey = base64_encode(str_repeat("\x22", 32));
        $clientId = base64_encode("\x0a\x14\x1e");
        $profile = <<<CONF
[Interface]
PrivateKey = {$privateKey}
Address = 172.16.0.2/32, 2606:4700:110:8a36:df92:102a:9602:fa18/128
MTU = 1280

[Peer]
PublicKey = {$peerPublicKey}
AllowedIPs = 0.0.0.0/0, ::/0
Endpoint = engage.cloudflareclient.com:2408
CONF;

        // Global rules must not allow route / warp outbound.
        $this->put(route('vps.outbound-rules.update'), [
            'outbound_rules' => '[{"domain_suffix":"openai.com","outbound":"warp"}]',
        ])->assertSessionHasErrors('outbound_rules');

        // Node rules referencing warp without WARP config must fail closed.
        $this->put(route('nodes.update', $node), [
            ...$this->nodeData($node),
            'outbound_rules' => '[{"domain_suffix":"openai.com","outbound":"warp"}]',
        ])->assertSessionHasErrors('outbound_rules');

        // Save WARP profile + custom route rules (including shorthand, domain_regex, domain_keyword, network, direct bypass).
        $rulesInput = json_encode([
            ['domain_suffix' => ['OpenAI.com', 'chatgpt.com'], 'outbound' => 'warp'],
            ['domain_keyword' => 'claude', 'action' => 'route', 'outbound' => 'warp'],
            ['domain_regex' => '(^|\\.)google\\.com$', 'outbound' => 'warp'],
            ['domain' => 'direct.openai.com', 'outbound' => 'direct'],
            ['network' => ['TCP', 'udp'], 'ip_cidr' => '1.1.1.1/32', 'outbound' => 'warp'],
        ], JSON_THROW_ON_ERROR);

        $this->put(route('nodes.update', $node), [
            ...$this->nodeData($node),
            'warp_profile' => $profile,
            'warp_reserved' => $clientId,
            'warp_mtu' => '1300',
            'warp_workers' => '2',
            'warp_persistent_keepalive' => '30',
            'warp_ipv6_enabled' => '1',
            'outbound_rules' => $rulesInput,
        ])->assertRedirect(route('nodes.edit', $node));

        $fresh = $node->fresh();
        $this->assertNotNull($fresh->warp_config);
        $this->assertNotSame($privateKey, $fresh->getRawOriginal('warp_config'));
        $this->assertStringNotContainsString($privateKey, (string) $fresh->getRawOriginal('warp_config'));
        $this->assertSame([10, 20, 30], $fresh->warp_config['reserved']);
        $this->assertSame(1300, $fresh->warp_config['mtu']);
        $this->assertSame(2, $fresh->warp_config['workers']);
        $this->assertSame(30, $fresh->warp_config['persistent_keepalive']);
        $this->assertTrue($fresh->warp_config['ipv6_enabled']);

        // Edit page and audit logs must never leak the private key.
        $this->get(route('nodes.edit', $fresh))
            ->assertOk()
            ->assertSee('engage.cloudflareclient.com:2408')
            ->assertSee('MTU 1300')
            ->assertDontSee($privateKey);
        $this->assertStringNotContainsString($privateKey, json_encode($fresh->toArray(), JSON_THROW_ON_ERROR));
        $auditJson = json_encode(\App\Models\NodeOperation::latest('id')->first()->values_after, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($privateKey, $auditJson);
        $this->assertStringContainsString('engage.cloudflareclient.com:2408', $auditJson);

        // Capability negotiation: v1+v2 without warp protocol must return 409.
        $baseHeaders = [
            'X-Nanmonee-Egress-Protocol' => 'nanmonee-egress-v1',
            'X-Nanmonee-Extended-Egress-Protocol' => 'nanmonee-egress-v2',
        ];
        $this->config($fresh, $baseHeaders)->assertConflict();
        $warpHeaders = [...$baseHeaders, 'X-Nanmonee-Warp-Protocol' => 'nanmonee-warp-v1'];
        $response = $this->config($fresh, $warpHeaders)->assertOk();
        $response->assertJsonPath('warp.private_key', $privateKey)
            ->assertJsonPath('warp.peer_public_key', $peerPublicKey)
            ->assertJsonPath('warp.endpoint_address', 'engage.cloudflareclient.com')
            ->assertJsonPath('warp.endpoint_port', 2408)
            ->assertJsonPath('warp.mtu', 1300)
            ->assertJsonPath('warp.workers', 2)
            ->assertJsonPath('warp.persistent_keepalive', 30)
            ->assertJsonPath('warp.reserved', [10, 20, 30])
            ->assertJsonPath('warp.ipv6_enabled', true)
            ->assertJsonPath('outbound_rules.0.action', 'route')
            ->assertJsonPath('outbound_rules.0.outbound', 'warp')
            ->assertJsonPath('outbound_rules.0.domain_suffix', ['openai.com', 'chatgpt.com']);

        // Tuning options without re-pasting profile preserves keys and updates fields.
        $this->put(route('nodes.update', $fresh), [
            ...$this->nodeData($fresh),
            'warp_mtu' => '1280',
            'warp_workers' => '1',
            'warp_ipv6_enabled' => '0',
            'warp_reserved' => 'none',
        ])->assertRedirect(route('nodes.edit', $fresh));
        $fresh->refresh();
        $this->assertSame($privateKey, $fresh->warp_config['private_key']);
        $this->assertSame(1280, $fresh->warp_config['mtu']);
        $this->assertSame(1, $fresh->warp_config['workers']);
        $this->assertFalse($fresh->warp_config['ipv6_enabled']);
        $this->assertArrayNotHasKey('reserved', $fresh->warp_config);

        // Cannot clear WARP while outbound_rules still reference warp.
        $this->put(route('nodes.update', $fresh), [
            ...$this->nodeData($fresh),
            'warp_clear' => '1',
        ])->assertSessionHasErrors('outbound_rules');

        // Clearing both rules and WARP succeeds cleanly.
        $this->put(route('nodes.update', $fresh), [
            ...$this->nodeData($fresh),
            'outbound_rules' => '[]',
            'warp_clear' => '1',
        ])->assertRedirect(route('nodes.edit', $fresh));
        $this->assertNull($fresh->fresh()->warp_config);
        $this->assertNull($fresh->fresh()->outbound_rules);
        $this->config($fresh->fresh())->assertOk()->assertJsonMissingPath('warp')->assertJsonMissingPath('outbound_rules');
    }

    public function test_invalid_warp_profiles_and_re2_incompatible_regex_are_rejected(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $node = $this->makeNode();

        $this->put(route('nodes.update', $node), [
            ...$this->nodeData($node),
            'warp_profile' => "[Interface]\nPrivateKey = invalid\nAddress = 172.16.0.2/32\n[Peer]\nPublicKey = invalid\nEndpoint = engage.cloudflareclient.com:2408",
        ])->assertSessionHasErrors('warp_profile');

        $this->put(route('nodes.update', $node), [
            ...$this->nodeData($node),
            'outbound_rules' => '[{"domain_regex":"(?=foo)bar","action":"reject"}]',
        ])->assertSessionHasErrors('outbound_rules');

        $this->put(route('nodes.update', $node), [
            ...$this->nodeData($node),
            'outbound_rules' => '[{"domain_suffix":"google.com","ip_cidr":"1.1.1.1/32","action":"reject"}]',
        ])->assertSessionHasErrors('outbound_rules');

        foreach (['"http"', '"ssh"', '""', '123', '[]', '["bittorrent","tls"]'] as $badProtocol) {
            $payload = '[{"protocol":'.$badProtocol.',"action":"reject"}]';
            $this->put(route('vps.outbound-rules.update'), ['outbound_rules' => $payload])->assertSessionHasErrors('outbound_rules');
            $this->put(route('nodes.update', $node), [...$this->nodeData($node), 'outbound_rules' => $payload])->assertSessionHasErrors('outbound_rules');
        }
    }

    public function test_protocol_egress_rule_normalizes_and_requires_capability_header(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $node = $this->makeNode(['is_active' => true]);

        $this->put(route('vps.outbound-rules.update'), [
            'outbound_rules' => '[{"protocol":["BitTorrent","bittorrent"],"action":"reject"}]',
        ])->assertRedirect(route('vps.outbound-rules.edit'));

        $expected = [['action' => 'reject', 'protocol' => ['bittorrent']]];
        $this->assertSame($expected, SiteOutboundSetting::findOrFail(1)->outbound_rules);

        $withoutProtocolCap = [
            'X-Nanmonee-Egress-Protocol' => 'nanmonee-egress-v1',
            'X-Nanmonee-Extended-Egress-Protocol' => 'nanmonee-egress-v2',
            'X-Nanmonee-Warp-Protocol' => 'nanmonee-warp-v1',
        ];
        $this->config($node, $withoutProtocolCap)->assertConflict();

        $withProtocolCap = [
            ...$withoutProtocolCap,
            'X-Nanmonee-Protocol-Egress' => 'nanmonee-egress-protocol-v1',
        ];
        $this->config($node, $withProtocolCap)->assertOk()->assertJsonPath('outbound_rules', $expected);

        // Removing the protocol rule restores compatibility with 0.16.0 agents.
        $this->put(route('vps.outbound-rules.update'), [
            'outbound_rules' => '[{"port":25,"action":"reject"}]',
        ])->assertRedirect(route('vps.outbound-rules.edit'));
        $this->config($node, $withoutProtocolCap)->assertOk()->assertJsonPath('outbound_rules', [['action' => 'reject', 'port' => [25]]]);

        // Node-level single string shorthand also normalizes and enforces capability header.
        $this->put(route('nodes.update', $node), [
            ...$this->nodeData($node),
            'outbound_rules' => '[{"protocol":"BitTorrent","action":"reject"}]',
        ])->assertRedirect(route('nodes.edit', $node));
        $this->config($node, $withoutProtocolCap)->assertConflict();
        $this->config($node, $withProtocolCap)->assertOk()->assertJsonPath('outbound_rules', [
            ['action' => 'reject', 'port' => [25]],
            ['action' => 'reject', 'protocol' => ['bittorrent']],
        ]);
    }

    public function test_remote_rule_set_crud_references_and_agent_snapshot(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $node = $this->makeNode(['is_active' => true]);
        $other = $this->makeNode(['is_active' => true], $this->makeVps(['public_address' => 'other.example.com']));
        $nodeUpdate = route('nodes.update', $node);
        $globalUpdate = route('vps.outbound-rules.update');
        $index = route('rule-sets.index');
        $data = [
            'tag' => 'geosite-telegram',
            'url' => 'https://fastly.jsdelivr.net/gh/SagerNet/sing-geosite@rule-set/geosite-telegram.srs',
            'is_active' => '0',
        ];
        $rules = '[{"rule_set":"geosite-telegram","action":"reject"}]';
        $nodeData = [...$this->nodeData($node), 'outbound_rules' => $rules];
        $this->get(route('rule-sets.create'))->assertOk();
        $this->post(route('rule-sets.store'), [...$data, 'url' => 'http://example.org/rules.srs'])->assertSessionHasErrors('url');
        $this->post(route('rule-sets.store'), $data)->assertRedirect($index);
        $set = OutboundRuleSet::sole();
        $edit = route('rule-sets.edit', $set);
        $update = route('rule-sets.update', $set);
        $destroy = route('rule-sets.destroy', $set);
        $this->get($index)->assertOk()->assertSee($data['tag'])->assertSee('已停用');
        $this->get($edit)->assertOk();
        $this->put($nodeUpdate, $nodeData)->assertSessionHasErrors('outbound_rules');
        $this->put($globalUpdate, ['outbound_rules' => $rules])->assertSessionHasErrors('outbound_rules');

        $data['is_active'] = '1';
        $this->put($update, $data)->assertRedirect($index);
        $this->get(route('nodes.edit', $node))->assertOk()->assertSee('可用标签 geosite-telegram');
        $this->put($nodeUpdate, $nodeData)->assertRedirect(route('nodes.edit', $node));
        $base = ['X-Nanmonee-Egress-Protocol' => 'nanmonee-egress-v1'];
        $capable = [...$base, 'X-Nanmonee-Rule-Set-Protocol' => 'nanmonee-rule-set-v1'];
        $this->config($node, $base)->assertConflict();
        $this->config($other)->assertOk()->assertJsonMissingPath('rule_set');
        $etag = $this->config($node, $capable)->assertOk()
            ->assertJsonPath('outbound_rules.0.rule_set', [$data['tag']])
            ->assertJsonPath('rule_set.0', ['type' => 'remote', 'tag' => $data['tag'], 'format' => 'binary', 'url' => $data['url']])
            ->headers->get('ETag');
        $this->put($update, [...$data, 'is_active' => '0'])->assertSessionHasErrors('rule_set');
        $this->put($update, [...$data, 'tag' => 'other-tag'])->assertSessionHasErrors('rule_set');
        $this->delete($destroy)->assertSessionHasErrors('rule_set');
        $this->config($node, [...$capable, 'If-None-Match' => $etag])->assertStatus(304);
        $this->put($update, [...$data, 'url' => 'https://example.org/telegram.srs'])->assertRedirect($index);
        $this->config($node, [...$capable, 'If-None-Match' => $etag])->assertOk()
            ->assertJsonPath('rule_set.0.url', 'https://example.org/telegram.srs');

        $this->put($globalUpdate, ['outbound_rules' => $rules])->assertRedirect();
        $this->put($nodeUpdate, [...$nodeData, 'outbound_rules' => '[]'])->assertRedirect();
        $this->delete($destroy)->assertSessionHasErrors('rule_set');
        $this->config($other, $capable)->assertOk()->assertJsonPath('rule_set.0.tag', $data['tag']);
        $this->put($globalUpdate, ['outbound_rules' => '[]'])->assertRedirect();
        $this->put($update, [...$data, 'is_active' => '0'])->assertRedirect($index);
        $this->delete($destroy)->assertRedirect($index);
        $this->assertDatabaseMissing('outbound_rule_sets', ['id' => $set->id]);

        $this->signIn(User::factory()->create());
        $this->get($index)->assertForbidden();
        $this->post(route('rule-sets.store'), $data)->assertForbidden();
    }

    private function config(Node $node, array $headers = []): TestResponse
    {
        return $this->get('https://localhost/api/node/v1/config', [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer '.$node->api_key,
            'X-Nanmonee-Node-Id' => (string) $node->id,
            ...$headers,
        ]);
    }

    private function nodeData(Node $node): array
    {
        return [
            ...$node->only(['name', 'port', 'server_name', 'handshake_address', 'handshake_port', 'sort_order']),
            'protocol' => $node->protocol->value,
        ];
    }
}
