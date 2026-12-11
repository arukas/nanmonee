<?php

namespace Tests\Feature;

use App\Enums\NodeProtocol;
use App\Models\AccessGroup;
use App\Models\Certificate;
use App\Models\Node;
use App\Models\NodeOperation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\AssertsDatabaseRestrictions;
use Tests\TestCase;

class NodeManagementTest extends TestCase
{
    use AssertsDatabaseRestrictions;
    use RefreshDatabase;

    private function payload(array $overrides = []): array
    {
        return [...[
            'name' => '西雅图测试节点', 'protocol' => NodeProtocol::Vless->value, 'port' => '31443',
            'server_name' => 'www.microsoft.com', 'handshake_address' => 'www.microsoft.com',
            'handshake_port' => '443', 'sort_order' => '0',
        ], ...$overrides];
    }

    private function node(array $overrides = []): Node
    {
        $vps = $overrides['vps'] ?? $this->makeVps();
        unset($overrides['vps']);

        return $this->makeNode(['server_name' => 'www.microsoft.com', 'handshake_address' => 'www.microsoft.com', ...$overrides], $vps);
    }

    private function snapshot(Node $node): array
    {
        $fresh = $node->fresh();
        $attributes = $fresh->getAttributes();

        return [
            ...\Illuminate\Support\Arr::only($attributes, ['vps_id', 'name', 'protocol', 'port', 'connect_address', 'server_name', 'handshake_address', 'handshake_port', 'certificate_id', 'tls_certificate_path', 'tls_private_key_path', 'sort_order', 'is_active', 'reality_public_key', 'api_key_version', 'api_key_rotated_at']),
            'traffic_multiplier' => $fresh->traffic_multiplier,
            'access_group_ids' => $fresh->accessGroups()->orderBy('access_groups.id')->pluck('access_groups.id')->all(),
            'outbound_rules' => $fresh->outbound_rules,
            'connect_port' => $fresh->connect_port,
            'warp_summary' => \App\NodeApi\WarpConfig::summary($fresh->warp_config),
            'hysteria2_ports' => $fresh->hysteria2_ports,
            'hysteria2_up_mbps' => $fresh->hysteria2_up_mbps,
            'hysteria2_down_mbps' => $fresh->hysteria2_down_mbps,
        ];
    }

    public function test_an_admin_manages_nodes_with_redacted_atomic_audits_and_stable_credentials(): void
    {
        $this->travelTo(now()->startOfSecond());
        $admin = User::factory()->admin()->create();
        $vps = $this->makeVps();
        $one = AccessGroup::create(['name' => '日常共享', 'is_active' => true]);
        $two = AccessGroup::create(['name' => '测试组', 'is_active' => true]);
        $this->signIn($admin);
        $this->get(route('nodes.index'))->assertOk()->assertSee('没有已启用的节点');
        $this->get(route('nodes.index', ['status' => 'all']))->assertOk()->assertSee('还没有节点配置');
        $this->get(route('nodes.create'))->assertOk()->assertSee($vps->name);
        $this->get(route('vps.nodes.create', $vps))->assertOk()->assertSee('Reality 握手目标')->assertSee('日常共享')
            ->assertSee('www.apple.com')->assertSee('更换后需重新验收')->assertSee($vps->public_address)
            ->assertSee('name="traffic_multiplier"', false)->assertSee('value="1.00"', false);
        $this->post(route('nodes.store', $vps), $this->payload([
            'access_group_ids' => [$two->id, $one->id], 'is_active' => true, 'actor_id' => 999,
            'reality_private_key' => 'injected-private', 'reality_public_key' => 'injected-public', 'reality_short_id' => 'injected-short',
        ]))->assertRedirect();
        $node = Node::sole();
        $this->assertFalse($node->is_active);
        $this->assertSame('1.00', $node->traffic_multiplier);
        $this->assertSame(NodeProtocol::Vless, $node->protocol);
        $this->assertSame('tcp', $node->getRawOriginal('transport'));
        $this->assertSame($vps->id, $node->vps_id);
        $this->assertSame([$one->id, $two->id], $node->accessGroups()->orderBy('access_groups.id')->pluck('access_groups.id')->all());
        $secret = $node->reality_private_key;
        $short = $node->reality_short_id;
        $cipher = $node->getRawOriginal('reality_private_key');
        $this->assertNotSame('injected-private', $secret);
        $this->assertNotSame('injected-public', $node->reality_public_key);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{16}\z/', $short);
        $this->assertSame(32, strlen(sodium_base642bin($secret, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING)));
        $this->assertSame($node->reality_public_key, sodium_bin2base64(sodium_crypto_scalarmult_base(sodium_base642bin($secret, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING)), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING));
        $this->assertNotSame($secret, $cipher);
        $this->assertSame($secret, Crypt::decryptString($cipher));
        $this->assertSame($short, Crypt::decryptString($node->getRawOriginal('reality_short_id')));
        $this->assertArrayNotHasKey('reality_private_key', $node->toArray());
        $this->assertArrayNotHasKey('reality_short_id', $node->toArray());
        foreach (['index', 'edit'] as $route) {
            $response = $this->get(route('nodes.'.$route, $route === 'edit' ? $node : []))->assertOk();
            foreach ([$secret, $short, $cipher] as $hidden) {
                $response->assertDontSee($hidden, false);
            }
        }
        $created = $this->snapshot($node);
        $this->put(route('nodes.update', $node), $this->payload([
            'name' => '共享节点', 'connect_address' => '2001:0db8::1', 'sort_order' => 20, 'traffic_multiplier' => '1.25',
            'access_group_ids' => [$one->id], 'is_active' => true, 'reality_private_key' => 'replacement',
        ]))->assertRedirect(route('nodes.edit', $node));
        $node->refresh();
        $this->assertSame('2001:db8::1', $node->connect_address);
        $this->assertSame('1.25', $node->traffic_multiplier);
        $this->get(route('nodes.edit', $node))->assertOk()->assertSee('value="1.25"', false);
        $this->assertFalse($node->is_active);
        $this->patch(route('nodes.status', $node), ['is_active' => '1', 'name' => 'injected'])->assertRedirect();
        $this->assertTrue($node->fresh()->is_active);
        $this->patch(route('nodes.status', $node), ['is_active' => '0'])->assertRedirect();
        $this->assertFalse($node->fresh()->is_active);
        $this->assertSame('共享节点', $node->fresh()->name);
        $this->assertSame($cipher, $node->fresh()->getRawOriginal('reality_private_key'));
        $this->assertSame($short, $node->fresh()->reality_short_id);
        $this->assertDatabaseCount('nodes', 1);
        $this->assertSame([$one->id], $node->accessGroups()->pluck('access_groups.id')->all());

        $updated = $this->snapshot($node);
        $enabled = [...$updated, 'is_active' => true];
        $operations = NodeOperation::orderBy('id')->get();
        $this->assertSame(['created', 'updated', 'enabled', 'disabled'], $operations->pluck('action')->all());
        $this->assertEquals([null, $created, $updated, $enabled], $operations->pluck('values_before')->all());
        $this->assertEquals([$created, $updated, $enabled, $updated], $operations->pluck('values_after')->all());
        foreach ($operations as $operation) {
            $this->assertSame($node->id, $operation->node->id);
            $this->assertSame($admin->id, $operation->actor->id);
            $this->assertTrue($operation->created_at->equalTo(now()));
            foreach ([$secret, $short, $cipher, 'reality_private_key', 'reality_short_id'] as $hidden) {
                $this->assertStringNotContainsString($hidden, $operation->toJson());
            }
        }
    }

    public function test_node_table_has_mobile_card_labels_and_actions(): void
    {
        $node = $this->node(['name' => '移动节点', 'is_active' => true, 'traffic_multiplier' => '1.50']);
        $this->signIn(User::factory()->admin()->create());

        $response = $this->get(route('nodes.index'))->assertOk();
        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);

        $this->assertSame(1, $xpath->query('//table[contains(@class, "table-cards") and contains(@class, "node-table")]//th[@scope="row"]//strong[text()="移动节点"]')->length);
        $this->assertSame(1, $xpath->query('//table[contains(@class, "table-cards") and contains(@class, "node-table")]//th[@scope="row"]//strong[text()="移动节点"]/following-sibling::span[contains(@class, "node-multiplier") and text()="1.50x"]')->length);
        $this->assertSame(1, $xpath->query('//td[@data-label="VPS / 访问组"]')->length);
        $this->assertSame(1, $xpath->query('//td[@data-label="通信状态"]')->length);
        $this->assertSame(1, $xpath->query('//td[@data-label="系统 / Agent"]')->length);
        $this->assertSame(1, $xpath->query('//a[@aria-label="编辑 移动节点" and @href="'.route('nodes.edit', $node).'"]')->length);
    }

    public function test_node_form_groups_fields_and_discloses_extended_help(): void
    {
        $vps = $this->makeVps();
        $this->signIn(User::factory()->admin()->create());

        $response = $this->get(route('vps.nodes.create', $vps))->assertOk();
        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);

        foreach (['基础连接', '安全与握手', '访问与排序'] as $heading) {
            $this->assertSame(1, $xpath->query('//section[contains(@class, "form-section")]/h3[text()="'.$heading.'"]')->length);
        }
        $this->assertSame(1, $xpath->query('//input[@id="port" and contains(@aria-describedby, "port-details")]')->length);
        $this->assertSame(1, $xpath->query('//details[contains(@class, "field-details")]//p[@id="port-details"]')->length);
        $this->assertSame(1, $xpath->query('//div[contains(@class, "form-actions-sticky")]//button[@type="submit"]')->length);
        $this->assertSame(1, $xpath->query('//aside[contains(@class, "guide-panel-sticky")]')->length);
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_inputs_leave_configuration_and_history_unchanged(string $field, mixed $value, ?string $errorField = null): void
    {
        $vps = $this->makeVps();
        $node = $this->node(['vps' => $vps, 'port' => 31443]);
        $original = $node->getRawOriginal();
        $this->signIn(User::factory()->admin()->create());
        $payload = $this->payload([$field => $value, 'port' => $field === 'port' ? $value : 31444]);
        $this->post(route('nodes.store', $vps), $payload)->assertSessionHasErrors($errorField ?? $field);
        $this->put(route('nodes.update', $node), $payload)->assertSessionHasErrors($errorField ?? $field);
        $this->assertSame($original, $node->fresh()->getRawOriginal());
        $this->assertDatabaseCount('nodes', 1);
        $this->assertDatabaseCount('node_operations', 0);
        $this->assertDatabaseCount('access_group_node', 0);
    }

    public static function invalidInputs(): array
    {
        return [
            ['name', null], ['name', '   '], ['name', str_repeat('名', 101)], ['name', []],
            ['protocol', 'latest'], ['protocol', 'hysteria'], ['protocol', []],
            ['connect_address', 'https://node.example'], ['connect_address', 'node.example:443'],
            ['connect_address', 'node.example/path'], ['connect_address', 'bad..example'],
            ['connect_address', '-bad.example'], ['connect_address', '256.1.2.3'],
            ['connect_address', '[2001:db8::1]'], ['connect_address', str_repeat('a', 64).'.example'],
            ['connect_address', '节点.example'], ['connect_address', []],
            ['port', 0], ['port', 65536], ['port', 1.5], ['port', '1e3'], ['port', []],
            ['server_name', '192.0.2.1'], ['server_name', 'name.example:443'], ['server_name', 'bad_name.example'],
            ['handshake_address', '2001:db8::1'], ['handshake_address', 'example.com:443'],
            ['handshake_port', 0], ['handshake_port', 65536], ['handshake_port', ''],
            ['sort_order', -1], ['sort_order', 2147483648], ['sort_order', 0.5],
            ['traffic_multiplier', '-0.01'], ['traffic_multiplier', '100.01'], ['traffic_multiplier', '0.001'],
            ['traffic_multiplier', '1e2'], ['traffic_multiplier', null], ['traffic_multiplier', []],
            ['access_group_ids', 'all'], ['access_group_ids', [99999], 'access_group_ids.0'], ['access_group_ids', [[]], 'access_group_ids.0'],
        ];
    }

    #[DataProvider('invalidCertificateInputs')]
    public function test_certificate_protocols_require_absolute_tls_paths(string $field, mixed $value): void
    {
        $vps = $this->makeVps();
        $this->signIn(User::factory()->admin()->create());
        $payload = [
            'name' => 'Hysteria 节点', 'protocol' => NodeProtocol::Hysteria2->value, 'port' => 10443,
            'server_name' => 'node.example.com',
            'tls_certificate_path' => '/etc/nanmonee/tls/fullchain.pem',
            'tls_private_key_path' => '/etc/nanmonee/tls/privkey.pem',
        ];
        $payload[$field] = $value;
        $this->post(route('nodes.store', $vps), $payload)->assertSessionHasErrors($field);
        $this->assertDatabaseCount('nodes', 0);
    }

    public static function invalidCertificateInputs(): array
    {
        return [['tls_certificate_path', 'relative.pem'], ['tls_private_key_path', '/etc/../bad'], ['tls_certificate_path', "bad\npath"]];
    }

    #[DataProvider('managedCertificateProtocols')]
    public function test_tls_nodes_can_select_a_certificate_from_the_panel(NodeProtocol $protocol): void
    {
        $certificate = $this->managedCertificate();
        $vps = $this->makeVps();
        $this->signIn(User::factory()->admin()->create());

        $this->get(route('vps.nodes.create', $vps))->assertOk()
            ->assertSee('name="certificate_id"', false)
            ->assertSee('节点文件路径');
        $this->post(route('nodes.store', $vps), [
            'name' => '托管证书节点', 'protocol' => $protocol->value, 'port' => 10443,
            'server_name' => 'node.example.com', 'certificate_id' => (string) $certificate->id,
            'sort_order' => 0,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $node = Node::sole();
        $this->assertSame($certificate->id, $node->certificate_id);
        $this->assertNull($node->tls_certificate_path);
        $this->assertNull($node->tls_private_key_path);
        $this->assertSame($certificate->id, NodeOperation::sole()->values_after['certificate_id']);
    }

    public function test_self_signed_certificate_dropdown_and_alert_warn_without_blocking_submit(): void
    {
        $selfSigned = $this->managedCertificate(['name' => '测试自签', 'source' => 'self_signed']);
        $trusted = $this->managedCertificate(['name' => '公网证书', 'source' => 'upload']);
        $vps = $this->makeVps();
        $this->signIn(User::factory()->admin()->create());

        $create = $this->get(route('vps.nodes.create', $vps))->assertOk()
            ->assertSee('data-self-signed="1"', false)
            ->assertSee('⚠ [自签] 测试自签')
            ->assertDontSee('⚠ [自签] 公网证书')
            ->assertSee('id="certificate-self-signed-warning"', false)
            ->assertSee('role="alert"', false)
            ->assertSee('存在被中间人攻击（MITM）的危险');
        $document = new \DOMDocument();
        $document->loadHTML('<?xml encoding="utf-8" ?>'.$create->getContent(), LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//option[@value="'.$selfSigned->id.'" and @data-self-signed="1"]')->length);
        $this->assertSame(1, $xpath->query('//option[@value="'.$trusted->id.'" and not(@data-self-signed)]')->length);
        $this->assertSame(1, $xpath->query('//div[@id="certificate-self-signed-warning" and @role="alert" and @data-self-signed-warning and @hidden]')->length);

        $this->post(route('nodes.store', $vps), [
            'name' => '自签节点', 'protocol' => NodeProtocol::AnyTls->value, 'port' => 10443,
            'server_name' => 'node.example.com', 'certificate_id' => (string) $selfSigned->id,
            'sort_order' => 0,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $node = Node::sole();
        $edit = $this->get(route('nodes.edit', $node))->assertOk();
        $editDocument = new \DOMDocument();
        $editDocument->loadHTML('<?xml encoding="utf-8" ?>'.$edit->getContent(), LIBXML_NOERROR);
        $editXpath = new \DOMXPath($editDocument);
        $this->assertSame(1, $editXpath->query('//div[@id="certificate-self-signed-warning" and @role="alert" and @data-self-signed-warning and not(@hidden)]')->length);
    }

    public static function managedCertificateProtocols(): array
    {
        return [[NodeProtocol::Hysteria2], [NodeProtocol::AnyTls], [NodeProtocol::Tuic]];
    }

    public function test_unusable_expired_mismatched_and_vless_certificate_bindings_are_not_allowed(): void
    {
        $vps = $this->makeVps();
        $this->signIn(User::factory()->admin()->create());
        $certificates = [
            $this->managedCertificate(['status' => 'pending']),
            $this->managedCertificate(['expires_at' => now()->subSecond()]),
            $this->managedCertificate(['domains' => ['other.example.com']]),
        ];

        foreach ($certificates as $certificate) {
            $this->post(route('nodes.store', $vps), [
                'name' => '非法证书节点', 'protocol' => 'anytls', 'port' => 10443,
                'server_name' => 'node.example.com', 'certificate_id' => $certificate->id,
            ])->assertSessionHasErrors('certificate_id');
        }
        $this->post(route('nodes.store', $vps), $this->payload(['certificate_id' => $certificates[0]->id]))->assertRedirect();
        $this->assertNull(Node::sole()->certificate_id);
        $this->assertDatabaseCount('nodes', 1);
    }

    public function test_limits_host_normalization_and_independent_generated_keys(): void
    {
        $vps = $this->makeVps();
        $other = $this->makeVps(['public_address' => 'other.example.com']);
        $this->signIn(User::factory()->admin()->create());
        $host = implode('.', [str_repeat('a', 63), str_repeat('b', 63), str_repeat('c', 63), str_repeat('d', 61)]);
        $this->post(route('nodes.store', $vps), $this->payload(['name' => str_repeat('节', 100), 'connect_address' => $host, 'port' => 1, 'handshake_port' => 65535, 'sort_order' => 2147483647]))->assertRedirect();
        $first = Node::sole();
        $this->assertSame($host, $first->connect_address);
        $this->post(route('nodes.store', $other), $this->payload(['connect_address' => 'NODE.EXAMPLE.COM', 'server_name' => 'WWW.MICROSOFT.COM', 'handshake_address' => '192.0.2.1', 'port' => 65535, 'handshake_port' => 1]))->assertRedirect();
        $second = Node::latest('id')->first();
        $this->assertSame('node.example.com', $second->connect_address);
        $this->assertSame('www.microsoft.com', $second->server_name);
        $this->assertNotSame($first->reality_private_key, $second->reality_private_key);
        $this->assertNotSame($first->reality_public_key, $second->reality_public_key);
        $this->assertNotSame($first->reality_short_id, $second->reality_short_id);
    }

    public function test_inactive_groups_can_only_be_retained_and_bindings_are_optional_or_explicitly_cleared(): void
    {
        $active = AccessGroup::create(['name' => '活跃组', 'is_active' => true]);
        $inactive = AccessGroup::create(['name' => '保留的旧分组', 'is_active' => false]);
        $vps = $this->makeVps();
        $node = $this->node(['vps' => $vps]);
        $node->accessGroups()->attach($inactive);
        $this->signIn(User::factory()->admin()->create());
        $this->get(route('vps.nodes.create', $vps))->assertOk()->assertDontSee('保留的旧分组');
        $this->get(route('nodes.edit', $node))->assertOk()->assertSee('保留的旧分组')->assertSee('已停用，可保留或移除');
        $this->post(route('nodes.store', $vps), $this->payload(['access_group_ids' => [$inactive->id]]))->assertSessionHasErrors('access_group_ids');
        $this->put(route('nodes.update', $node), $this->payload(['access_group_ids' => [$inactive->id, $active->id]]))->assertRedirect();
        $this->put(route('nodes.update', $node), $this->payload(['name' => '保留原组']))->assertRedirect();
        $this->assertSame([$active->id, $inactive->id], $node->accessGroups()->orderBy('access_groups.id')->pluck('access_groups.id')->all());
        $this->put(route('nodes.update', $node), $this->payload(['access_group_ids' => [$active->id, $active->id]]))->assertSessionHasErrors('access_group_ids.0');
        $this->put(route('nodes.update', $node), $this->payload(['access_group_ids' => null]))->assertRedirect();
        $this->assertSame([], $node->accessGroups()->pluck('access_groups.id')->all());
        $this->put(route('nodes.update', $node), $this->payload(['access_group_ids' => [$inactive->id]]))->assertSessionHasErrors('access_group_ids');
        $this->assertDatabaseCount('nodes', 1);
        $this->assertDatabaseCount('node_operations', 3);
    }

    public function test_group_status_is_rechecked_inside_the_creation_transaction(): void
    {
        $group = AccessGroup::create(['name' => '组', 'is_active' => true]);
        $vps = $this->makeVps();
        $this->signIn(User::factory()->admin()->create());
        Node::creating(fn () => $group->update(['is_active' => false]));
        try {
            $this->post(route('nodes.store', $vps), $this->payload(['access_group_ids' => [$group->id]]))->assertSessionHasErrors('access_group_ids');
        } finally {
            Node::flushEventListeners();
        }
        $this->assertTrue($group->fresh()->is_active);
        $this->assertDatabaseCount('nodes', 0);
        $this->assertDatabaseCount('node_operations', 0);
    }

    public function test_noop_updates_preserve_credentials_timestamps_and_audits(): void
    {
        $node = $this->node(['traffic_multiplier' => '2.00']);
        $original = $node->getRawOriginal();
        $this->travel(1)->hours();
        $this->signIn(User::factory()->admin()->create());
        $this->put(route('nodes.update', $node), $this->payload(['name' => $node->name, 'port' => $node->port]))->assertRedirect();
        $this->patch(route('nodes.status', $node), ['is_active' => false])->assertRedirect();
        $this->assertSame($original, $node->fresh()->getRawOriginal());
        $this->assertDatabaseCount('node_operations', 0);
    }

    public function test_protocol_and_vps_cannot_be_changed_after_creation(): void
    {
        $vps = $this->makeVps();
        $other = $this->makeVps(['public_address' => 'other.example.com']);
        $node = $this->node(['vps' => $vps]);
        $this->signIn(User::factory()->admin()->create());
        $this->put(route('nodes.update', $node), $this->payload(['protocol' => NodeProtocol::Hysteria2->value]))
            ->assertSessionHasErrors('protocol');
        $this->put(route('nodes.update', $node), $this->payload(['vps_id' => $other->id, 'name' => '注入 VPS']))->assertRedirect();
        $node->refresh();
        $this->assertSame($vps->id, $node->vps_id);
        $this->assertSame('注入 VPS', $node->name);
    }

    #[DataProvider('restrictedActors')]
    public function test_restricted_actors_cannot_read_or_mutate_nodes(string $actor): void
    {
        $vps = $this->makeVps();
        $node = $this->node(['vps' => $vps]);
        if ($actor !== 'guest') {
            $viewer = User::factory()->create(['is_admin' => $actor !== 'member', 'is_active' => $actor !== 'inactive']);
            $this->signIn($viewer);
            if ($actor === 'invalid session') {
                $this->withSession(['auth_version' => $viewer->auth_version - 1]);
            }
            if ($actor === 'member') {
                $this->get(route('usage'))->assertOk()->assertDontSee(route('nodes.index'));
            }
        }
        foreach ([['get', route('nodes.index'), []], ['get', route('nodes.create'), []],
            ['get', route('vps.nodes.create', $vps), []], ['post', route('nodes.store', $vps), $this->payload()],
            ['get', route('nodes.edit', $node), []], ['put', route('nodes.update', $node), $this->payload(['name' => '未授权'])],
            ['patch', route('nodes.status', $node), ['is_active' => true]],
        ] as [$method, $url, $payload]) {
            $response = $this->{$method}($url, $payload);
            if ($actor === 'member') {
                $response->assertForbidden();
            } else {
                $response->assertRedirect(route('login'));
            }
        }
        $this->assertDatabaseCount('nodes', 1);
        $this->assertDatabaseCount('node_operations', 0);
        $this->assertFalse($node->fresh()->is_active);
    }

    public static function restrictedActors(): array
    {
        return [['guest'], ['member'], ['inactive'], ['invalid session']];
    }

    #[DataProvider('invalidStatuses')]
    public function test_invalid_statuses_are_rejected(mixed $value): void
    {
        $node = $this->node();
        $this->signIn(User::factory()->admin()->create());
        $this->patch(route('nodes.status', $node), ['is_active' => $value])->assertSessionHasErrors('is_active');
        $this->assertFalse($node->fresh()->is_active);
        $this->assertDatabaseCount('node_operations', 0);
    }

    public static function invalidStatuses(): array
    {
        return [[null], ['enabled'], [2], [[]]];
    }

    #[DataProvider('mutations')]
    public function test_audit_failures_roll_back_configuration_credentials_and_bindings(string $mutation): void
    {
        $vps = $this->makeVps();
        $node = $this->node(['vps' => $vps]);
        $original = $node->getRawOriginal();
        $group = AccessGroup::create(['name' => '原组', 'is_active' => true]);
        $node->accessGroups()->attach($group);
        $this->signIn(User::factory()->admin()->create())->withoutExceptionHandling();
        NodeOperation::creating(fn () => throw new RuntimeException('History unavailable'));
        try {
            match ($mutation) {
                'create' => $this->post(route('nodes.store', $vps), $this->payload(['port' => 31445, 'access_group_ids' => [$group->id]])),
                'update' => $this->put(route('nodes.update', $node), $this->payload(['name' => '更新', 'access_group_ids' => []])),
                'status' => $this->patch(route('nodes.status', $node), ['is_active' => true]),
            };
            $this->fail('History failure must roll back changes.');
        } catch (RuntimeException $exception) {
            $this->assertSame('History unavailable', $exception->getMessage());
        } finally {
            NodeOperation::flushEventListeners();
        }
        $this->assertSame($original, $node->fresh()->getRawOriginal());
        $this->assertSame([$group->id], $node->accessGroups()->pluck('access_groups.id')->all());
        $this->assertDatabaseCount('nodes', 1);
        $this->assertDatabaseCount('node_operations', 0);
    }

    public static function mutations(): array
    {
        return [['create'], ['update'], ['status']];
    }

    public function test_secrets_are_not_flashed_on_validation_errors(): void
    {
        $vps = $this->makeVps();
        $this->signIn(User::factory()->admin()->create());
        $this->post(route('nodes.store', $vps), $this->payload(['name' => '', 'reality_private_key' => 'secret-input', 'reality_short_id' => 'short-input']))
            ->assertSessionHasErrors('name')->assertSessionMissing('_old_input.reality_private_key')->assertSessionMissing('_old_input.reality_short_id');
    }

    public function test_node_filter_has_a_search_landmark_and_explicit_submit_control(): void
    {
        $this->makeVps();
        $this->signIn(User::factory()->admin()->create());

        $response = $this->get(route('nodes.index'))->assertOk();
        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);

        $this->assertSame(1, $xpath->query('//search//select[@id="status-filter" and not(@onchange)]')->length);
        $this->assertSame(1, $xpath->query('//search//select[@id="vps-filter" and not(@onchange)]')->length);
        $this->assertSame(1, $xpath->query('//search//button[@type="submit" and not(ancestor::noscript) and normalize-space()="筛选"]')->length);
    }

    public function test_node_list_defaults_to_active_nodes_and_supports_status_filters(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $vps = $this->makeVps();
        $other = $this->makeVps(['public_address' => 'other.example.com']);
        $active = $this->node(['vps' => $vps, 'name' => '启用节点', 'is_active' => true, 'sort_order' => 1]);
        $inactive = $this->node(['vps' => $vps, 'name' => '停用节点', 'is_active' => false, 'sort_order' => 2]);
        $otherInactive = $this->node(['vps' => $other, 'name' => '另一停用节点', 'is_active' => false, 'sort_order' => 3]);

        $this->get(route('nodes.index'))
            ->assertOk()
            ->assertSee('启用节点')
            ->assertDontSee('停用节点')
            ->assertViewHas('selectedStatus', 'active')
            ->assertViewHas('nodes', fn ($nodes) => $nodes->modelKeys() === [$active->id]);

        $this->get(route('nodes.index', ['status' => 'invalid']))
            ->assertOk()
            ->assertViewHas('selectedStatus', 'active')
            ->assertViewHas('nodes', fn ($nodes) => $nodes->modelKeys() === [$active->id]);

        $this->get(route('nodes.index', ['status' => 'inactive']))
            ->assertOk()
            ->assertSee('停用节点')
            ->assertSee('另一停用节点')
            ->assertDontSee('启用节点')
            ->assertViewHas('nodes', fn ($nodes) => $nodes->modelKeys() === [$inactive->id, $otherInactive->id]);

        $this->get(route('nodes.index', ['status' => 'inactive', 'vps_id' => $other->id]))
            ->assertOk()
            ->assertViewHas('nodes', fn ($nodes) => $nodes->modelKeys() === [$otherInactive->id]);

        $this->get(route('nodes.index', ['status' => 'all']))
            ->assertOk()
            ->assertViewHas('nodes', fn ($nodes) => $nodes->modelKeys() === [$active->id, $inactive->id, $otherInactive->id]);
    }

    public function test_nodes_are_sorted_filtered_paginated_escaped_and_missing_nodes_return_404(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $vps = $this->makeVps();
        $other = $this->makeVps(['public_address' => 'other.example.com']);
        $late = $this->node(['vps' => $vps, 'is_active' => true, 'sort_order' => 100]);
        $first = $this->node(['vps' => $vps, 'is_active' => true, 'name' => '<script>alert(1)</script>', 'sort_order' => 0]);
        $second = $this->node(['vps' => $vps, 'is_active' => true, 'sort_order' => 0]);
        for ($i = 0; $i < 13; $i++) {
            $this->node(['vps' => $vps, 'is_active' => true, 'sort_order' => $i + 1]);
        }
        $foreign = $this->node(['vps' => $other, 'is_active' => true, 'sort_order' => 0]);
        $this->get(route('nodes.index'))->assertOk()->assertSee('下一页')->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false)
            ->assertViewHas('nodes', fn ($nodes) => $nodes->count() === 15 && array_slice($nodes->modelKeys(), 0, 2) === [$first->id, $second->id]);
        $this->get(route('nodes.index', ['page' => 2]))->assertOk()->assertSee('上一页')->assertViewHas('nodes', fn ($nodes) => $nodes->count() === 2 && $nodes->last()->id === $late->id);
        $this->get(route('nodes.index', ['vps_id' => $other->id]))->assertOk()->assertViewHas('nodes', fn ($nodes) => $nodes->modelKeys() === [$foreign->id]);
        $this->get(route('nodes.edit', ['node' => 99999]))->assertNotFound();
        $this->put(route('nodes.update', ['node' => 99999]), $this->payload())->assertNotFound();
        $this->patch(route('nodes.status', ['node' => 99999]), ['is_active' => true])->assertNotFound();
    }

    public function test_nodes_groups_and_actors_with_references_cannot_be_hard_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $group = AccessGroup::create(['name' => '绑定组', 'is_active' => true]);
        $vps = $this->makeVps();
        $this->signIn($admin);
        $this->post(route('nodes.store', $vps), $this->payload(['access_group_ids' => [$group->id]]))->assertRedirect();
        $node = Node::sole();
        $this->delete(route('nodes.update', $node))->assertStatus(405);
        foreach ([$node, $group, $admin, $vps] as $model) {
            $this->assertForeignKeyRestriction($this->assertDatabaseRestricts(fn () => $model->delete(), 'Referenced entities must be retained.'));
        }
        $this->assertDatabaseCount('nodes', 1);
        $this->assertDatabaseCount('node_operations', 1);
        $this->assertDatabaseCount('access_group_node', 1);
    }

    private function managedCertificate(array $overrides = []): Certificate
    {
        return Certificate::forceCreate([
            'name' => '可选证书',
            'source' => 'self_signed',
            'domains' => ['node.example.com'],
            'certificate_pem' => 'certificate',
            'private_key_pem' => 'private',
            'status' => 'active',
            'issued_at' => now(),
            'expires_at' => now()->addDays(60),
            'revision' => 1,
            ...$overrides,
        ]);
    }
}
