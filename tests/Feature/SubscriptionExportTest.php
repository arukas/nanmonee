<?php

namespace Tests\Feature;

use App\Enums\NodeProtocol;
use App\Enums\ResetMode;
use App\Models\AccessGroup;
use App\Models\Certificate;
use App\Models\MemberAssignment;
use App\Models\Node;
use App\Models\Plan;
use App\Models\User;
use App\Models\Vps;
use App\Services\MemberCredentialService;
use App\Services\NodeAccess;
use App\Subscriptions\SubscriptionFormat;
use Symfony\Component\Yaml\Yaml;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\DatabaseSnapshot;
use Tests\TestCase;

class SubscriptionExportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $member;
    private AccessGroup $group;
    private Node $node;
    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-17T12:00:00Z'));
        $this->admin = User::factory()->admin()->create();
        $this->group = AccessGroup::create(['name' => '个人授权组', 'is_active' => true]);
        $this->plan = Plan::create(['name' => '默认模板', 'quota_gib' => 1, 'reset_mode' => ResetMode::Never, 'is_active' => true]);
        $this->plan->accessGroups()->attach($this->group);
        $this->member = $this->member();
        $this->node = $this->node(['port' => 31443]);
    }

    #[DataProvider('formats')]
    public function test_export_matches_the_pinned_client_contract_without_a_login_session(string $format, string $extension, string $type, string $version): void
    {
        $this->node->vps->update(['name' => 'gc-tyo']);
        $this->node->update(['traffic_multiplier' => '0.50']);
        $this->member->credential->forceFill(['connection_uuid' => '11111111-1111-4111-8111-111111111111'])->save();
        $before = $this->snapshot();
        $response = $this->export($format)->assertOk()
            ->assertHeader('Content-Type', $type.'; charset=UTF-8')
            ->assertHeader('Content-Disposition', 'attachment; filename="nanmonee-'.$format.'.'.$extension.'"')
            ->assertHeader('X-Subscription-Version', $format.'/'.$version)
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertContent(file_get_contents(base_path('tests/Fixtures/subscriptions/'.$format.'-'.$version.'.'.$extension)));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertFalse($response->headers->has('Set-Cookie'));
        $this->assertFalse($response->headers->has('ETag'));
        $this->export($format, null, ['If-None-Match' => '*'])->assertOk();
        $this->assertSame($before, $this->snapshot());
    }

    public function test_display_name_is_shared_with_preview_and_does_not_change_legacy_filtering(): void
    {
        $this->node->vps->update(['name' => 'gc-tyo', 'country_code' => 'HK']);
        $this->node->update(['traffic_multiplier' => 0]);
        $name = '🇭🇰 验收节点 [0x]';
        $this->assertSame($name, $this->config('mihomo')['proxies'][0]['name']);
        $url = 'https://localhost/s/'.$this->member->credential->subscription_token.'?filter=';
        $this->get($url.rawurlencode('[0x]'))->assertForbidden();
        $this->get($url.rawurlencode('验收'))->assertOk()->assertSee($name);
        $this->signIn($this->member)->get('https://localhost/subscription')->assertOk()->assertSee($name);
        $this->assertSame('验收节点', $this->node->fresh()->name);
    }

    public function test_auto_matches_fixed_exports_and_logs_the_selected_format(): void
    {
        $this->setSubscriptionToken(str_repeat('a', 32));
        $this->assertSame('/api/subscriptions', route('subscriptions.auto', [], false));
        foreach ([
            'mihomo' => ['miHoMo/1', 'Clash.Meta', 'Clash%20Verge', 'FlClash', 'clash for Windows'],
            'sing-box' => ['Sing%2DBox', 'singbox', 'SFM/1', 'SFI', 'sfa', 'Hiddify'],
            'qx/nodes' => ['Quantumult%20X/1', 'quantumult+x', 'QuanX', 'qx'],
            'shadowrocket' => ['Shadowrocket', 'Shadowrocket/2.2.70 CFNetwork/1568 Darwin/24.0', 'sHaDoW%52ocket'],
            'v2rayn' => ['', 'Mozilla/5.0', 'v2rayN', 'unknown'],
        ] as $format => $agents) {
            $fixed = $this->export($format, null, ['User-Agent' => 'Sub-Store'])->assertOk();
            foreach ($agents as $agent) {
                $response = $this->auto($agent)->assertOk()->assertContent($fixed->getContent())
                    ->assertHeader('Vary', 'User-Agent')->assertHeader('Profile-Update-Interval', '24')
                    ->assertHeader('Subscription-Userinfo', 'upload=200; download=300; total='.MemberAssignment::BYTES_PER_GIB.'; expire=0');
                foreach (['Content-Disposition', 'Content-Type', 'Cache-Control', 'Referrer-Policy', 'X-Content-Type-Options', 'X-Subscription-Version'] as $header) {
                    $response->assertHeader($header, $fixed->headers->get($header));
                }
                $record = DB::table('subscription_request_logs')->latest('id')->first();
                $this->assertSame(str_replace('/', '-', $format), $record->format);
                $this->assertSame($this->member->id, $record->user_id);
                $this->assertFalse((bool) $record->is_legacy);
            }
        }
        $token = $this->member->credential->subscription_token;
        $this->legacy($token, ['User-Agent' => 'unknown'])->assertOk()->assertContent($this->export('mihomo')->getContent());
        $this->legacy($token, ['User-Agent' => 'Shadowrocket'])->assertOk()->assertContent($this->export('shadowrocket')->getContent());
    }

    public function test_auto_substore_only_serves_the_plain_scoped_node_list(): void
    {
        $credential = $this->member->credential;
        $this->auto('Sub-Store Clash')->assertForbidden();
        $credential->forceFill(['subscription_formats' => ['sub-store'], 'substore_encrypted' => false])->save();
        $scoped = $credential->channelToken('sub-store');
        $plain = $this->export('sub-store/'.$credential->id, $scoped)->assertOk()->getContent();
        $this->auto('SUB%2Dstore')->assertOk()->assertContent($plain)->assertHeader('Vary', 'User-Agent')
            ->assertSee('proxies: [', false)->assertDontSee('proxy-groups:', false);
        $this->auto('substore')->assertOk()->assertContent($plain);
        $this->auto('Clash')->assertForbidden();
        $this->get('https://localhost/api/subscriptions?token='.$scoped, ['User-Agent' => 'Sub-Store'])->assertUnauthorized();
        $credential->forceFill(['subscription_formats' => ['sub-store', 'mihomo', 'v2rayn'], 'substore_encrypted' => true])->save();
        $this->auto('Sub-Store Clash')->assertForbidden()->assertExactJson(['message' => 'Forbidden']);
        $this->export('sub-store/'.$credential->id, $scoped)->assertUnauthorized();
        $this->assertDatabaseHas('subscription_request_logs', ['format' => 'sub-store', 'user_id' => $this->member->id, 'status' => 403]);
    }

    public function test_auto_never_falls_back_when_disabled_or_incompatible(): void
    {
        $credential = $this->member->credential;
        $this->node->update(['is_active' => false]);
        $this->node(['protocol' => NodeProtocol::Tuic]);
        $this->auto('QX')->assertConflict();
        $credential->forceFill(['subscription_formats' => ['v2rayn']])->save();
        foreach (['QX', 'FlClash', 'SFI', 'Shadowrocket'] as $agent) {
            $this->auto($agent)->assertForbidden();
        }
        $this->auto('unknown')->assertOk();
        $credential->forceFill(['subscription_formats' => ['mihomo']])->save();
        $this->auto('unknown')->assertForbidden();
        $this->group->update(['is_active' => false]);
        $this->auto('Mihomo')->assertForbidden();
    }

    public function test_auto_requires_https_and_only_the_raw_query_token_and_scrubs_logs(): void
    {
        $credential = $this->member->credential;
        $token = $credential->subscription_token;
        $path = 'localhost/api/subscriptions?token='.$token;
        $this->get('http://'.$path)->assertBadRequest();
        $this->call('GET', 'https://'.$path, [], [], [], [], 'body')->assertUnauthorized();
        $this->get('https://'.$path.'&flag=qx')->assertUnauthorized();
        $this->get('https://localhost/api/subscriptions', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
        $this->auto('QX '.$token.' '.$credential->connection_uuid)->assertOk();
        $this->assertDatabaseHas('subscription_request_logs', ['format' => 'qx-nodes', 'user_agent' => 'QX    ', 'status' => 200]);
        $this->setSubscriptionToken(str_repeat('a', 32));
        $this->auto('SFI '.str_repeat('%61', 32))->assertOk();
        $this->assertDatabaseHas('subscription_request_logs', ['format' => 'sing-box', 'user_agent' => '', 'status' => 200]);
        $this->get('https://'.$path)->assertUnauthorized();
    }

    private function auto(string $agent)
    {
        return $this->get('https://localhost/api/subscriptions?token='.$this->member->credential->subscription_token, ['User-Agent' => $agent]);
    }

    public function test_formats_expose_only_the_current_members_public_connection_parameters(): void
    {
        $other = $this->member();
        foreach (self::formats() as [$format]) {
            $response = $this->export($format)->assertOk();
            $body = $this->decodedContent($format, $response->getContent());
            $this->assertStringContainsString($this->member->credential->connection_uuid, $body);
            $this->assertStringContainsString($this->node->reality_public_key, $body);
            $this->assertStringContainsString($this->node->reality_short_id, $body);
            foreach ([$this->node->reality_private_key, $this->node->api_key, $this->node->api_key_hash,
                $this->node->getRawOriginal('reality_short_id'), $other->credential->connection_uuid,
                $other->credential->subscription_token, $this->member->credential->subscription_token,
                $this->member->credential->subscription_token_hash, $this->member->credential->getRawOriginal('connection_uuid'),
                $this->member->username, $this->member->password] as $secret) {
                $response->assertDontSee($secret, false);
                $this->assertStringNotContainsString($secret, $body);
            }
        }
    }

    public function test_subscriptions_publish_the_frontend_port_instead_of_the_listener(): void
    {
        $this->node->update(['connect_port' => 443]);
        $this->export('mihomo')->assertOk()->assertSee('"port":443', false)->assertDontSee('31443', false);
        $this->export('sing-box')->assertOk()->assertJsonPath('outbounds.1.server_port', 443);
        $this->export('qx')->assertOk()->assertSee('vless=node.example.com:443,', false);
        $v2rayn = $this->decodedContent('v2rayn', $this->export('v2rayn')->assertOk()->getContent());
        $this->assertStringContainsString('@node.example.com:443?', $v2rayn);
        $this->assertStringNotContainsString('31443', $v2rayn);
        $this->assertSame(31443, $this->node->fresh()->port);
    }

    #[DataProvider('invalidQueries')]
    public function test_malformed_missing_extra_and_repeated_token_parameters_are_rejected(string $query): void
    {
        $query = str_replace('TOKEN', $this->member->credential->subscription_token, $query);
        $this->get('https://localhost/api/subscriptions'.$query)->assertUnauthorized()->assertExactJson(['message' => 'Unauthorized']);
        foreach (self::formats() as [$format]) {
            $this->get('https://localhost/api/subscriptions/'.$format.$query)->assertUnauthorized()
                ->assertExactJson(['message' => 'Unauthorized'])->assertHeader('Referrer-Policy', 'no-referrer');
        }
    }

    public static function invalidQueries(): array
    {
        return [
            'missing' => [''], 'empty' => ['?token='], 'array' => ['?token[]=TOKEN'],
            'short' => ['?token='.str_repeat('a', 63)], 'long' => ['?token='.str_repeat('a', 65)],
            'uppercase' => ['?token='.str_repeat('A', 64)], 'unknown' => ['?token='.str_repeat('0', 64)],
            'repeated' => ['?token=TOKEN&token=TOKEN'], 'member injection' => ['?token=TOKEN&user_id=1'],
            'version guessing' => ['?token=TOKEN&version=1.15'], 'encoded name' => ['?%74oken=TOKEN'],
        ];
    }

    public function test_https_body_method_and_format_boundaries_do_not_redirect_or_leak_credentials(): void
    {
        $token = $this->member->credential->subscription_token;
        foreach (self::formats() as [$format]) {
            $url = '/api/subscriptions/'.$format.'?token='.$token;
            $this->get('http://localhost'.$url)->assertBadRequest()->assertExactJson(['message' => 'Bad Request']);
            $this->call('GET', 'https://localhost'.$url, [], [], [], [], 'unexpected body')->assertUnauthorized();
            $this->post('https://localhost'.$url, ['token' => $token])->assertStatus(405);
            $this->get('https://localhost/api/subscriptions/'.$format, ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
            $this->export($format, $this->node->api_key)->assertUnauthorized();
            $this->export($format, $this->member->credential->connection_uuid)->assertUnauthorized();
            $this->head('https://localhost'.$url)->assertOk()->assertContent('');
        }
        $this->get('https://localhost/api/subscriptions/clash?token='.$token)->assertNotFound()->assertDontSee($token, false);
        $this->post('https://localhost/api/subscriptions/clash?token='.$token)->assertNotFound();
    }

    #[DataProvider('entitlements')]
    public function test_subscription_and_node_sync_share_personal_entitlement_rules(array $attributes, bool $allowed): void
    {
        if (array_key_exists('quota_gib', $attributes)) {
            $this->plan->update(['quota_gib' => $attributes['quota_gib']]);
            unset($attributes['quota_gib']);
        }
        $this->member->assignment->forceFill($attributes)->save();
        foreach (self::formats() as [$format]) {
            $this->export($format)->assertStatus($allowed ? 200 : 403);
        }
        $this->assertSame($allowed ? [$this->member->id] : [], app(NodeAccess::class)->members($this->node)->pluck('user_id')->all());
    }

    public static function entitlements(): array
    {
        return NodeSyncTest::entitlements();
    }

    public function test_inactive_administrator_unassigned_and_removed_credentials_cannot_export(): void
    {
        $token = $this->member->credential->subscription_token;
        foreach (['is_active' => false, 'is_admin' => true] as $field => $value) {
            $this->member->forceFill([$field => $value])->save();
            foreach (self::formats() as [$format]) {
                $this->export($format, $token)->assertForbidden();
            }
            $this->member->forceFill([$field => ! $value])->save();
        }
        $this->member->assignment->delete();
        foreach (self::formats() as [$format]) {
            $this->export($format, $token)->assertForbidden();
        }
        DB::table('member_credential_operations')->delete();
        $this->member->credential->delete();
        foreach (self::formats() as [$format]) {
            $this->export($format, $token)->assertUnauthorized();
        }
    }

    public function test_members_only_receive_bound_plan_active_group_nodes_once_in_stable_sort_order(): void
    {
        $otherGroup = AccessGroup::create(['name' => '其他未绑定组', 'is_active' => true]);
        $overlapGroup = AccessGroup::create(['name' => '重叠授权组', 'is_active' => true]);
        $inactiveGroup = AccessGroup::create(['name' => '停用组', 'is_active' => false]);
        $second = $this->node(['sort_order' => 1, 'name' => "重复名: \"x\"\nproxies: [DIRECT] # 测试"]);
        $first = $this->node(['sort_order' => 0, 'name' => $second->name, 'connect_address' => '2001:db8::1']);
        $this->node->update(['sort_order' => 1]);
        $this->plan->accessGroups()->attach($overlapGroup);
        $first->accessGroups()->attach($overlapGroup);
        $denied = $this->node(['name' => '仅其他组']);
        $denied->accessGroups()->sync([$otherGroup->id]);
        $disabled = $this->node(['name' => '停用节点', 'is_active' => false]);
        $inactive = $this->node(['name' => '停用组节点']);
        $inactive->accessGroups()->sync([$inactiveGroup->id]);
        $this->plan->accessGroups()->attach($inactiveGroup);
        $first->accessGroups()->attach($inactiveGroup);

        foreach (self::formats() as [$format]) {
            $raw = $this->export($format)->getContent();
            $body = $this->decodedContent($format, $raw);
            $names = match ($format) {
                'mihomo' => array_column($this->config($format)['proxies'], 'name'),
                'sing-box' => array_column(array_slice($this->config($format)['outbounds'], 1), 'tag'),
                'qx' => preg_match_all('/, tag=([^\n]+)/u', $body, $matches) ? $matches[1] : [],
                'shadowrocket' => array_column(Yaml::parse($body)['proxies'], 'name'),
                'v2rayn' => array_map(
                    static fn (string $line) => rawurldecode((string) parse_url($line, PHP_URL_FRAGMENT)),
                    explode("\n", $body)
                ),
            };
            $hostileName = $format === 'qx' ? '重复名: "x" proxies: DIRECT 测试' : $second->name;
            $this->assertSame([$hostileName.' [1x]', $this->node->name.' [1x]', $hostileName.' [1x]'], $names);
            foreach ([$denied, $disabled, $inactive] as $node) {
                $this->assertStringNotContainsString($node->name, $body);
                $this->assertStringNotContainsString(rawurlencode($node->name), $body);
            }
        }
        $this->assertCount(3, app(NodeAccess::class)->nodes($this->member->credential));
    }

    public function test_no_nodes_is_forbidden_and_group_node_account_and_quota_recovery_restore_all_formats(): void
    {
        foreach (self::formats() as [$format]) {
            $this->group->update(['is_active' => false]);
            $this->export($format)->assertForbidden()->assertExactJson(['message' => 'Forbidden']);
            $this->group->update(['is_active' => true]);
            $this->node->update(['is_active' => false]);
            $this->export($format)->assertForbidden();
            $this->node->update(['is_active' => true]);
            $this->member->assignment->forceFill(['upload_bytes' => MemberAssignment::BYTES_PER_GIB - 300, 'download_bytes' => 300])->save();
            $this->export($format)->assertForbidden();
            $this->member->assignment->forceFill(['upload_bytes' => 0, 'download_bytes' => 0])->save();
            $this->export($format)->assertOk();
        }
    }

    public function test_reset_revokes_all_old_links_and_updates_all_formats_for_this_member(): void
    {
        $other = $this->member();
        $otherBefore = $other->credential->getRawOriginal();
        $token = $this->member->credential->subscription_token;
        $uuid = $this->member->credential->connection_uuid;
        app(MemberCredentialService::class)->rotate($this->admin, $this->member, 1, 1);
        $newUuid = $this->member->fresh()->credential->connection_uuid;
        foreach ([...self::formats(), ['qx/nodes']] as [$format]) {
            $this->export($format, $token, ['If-None-Match' => '*'])->assertUnauthorized();
            $body = $this->decodedContent($format, $this->export($format)->assertOk()->getContent());
            $this->assertStringContainsString($newUuid, $body);
            $this->assertStringNotContainsString($uuid, $body);
        }
        $this->assertSame($otherBefore, $other->fresh()->credential->getRawOriginal());
    }

    public function test_weekly_exports_keep_primary_counters_and_resume_at_each_boundary(): void
    {
        $token = str_repeat('a', 32);
        $this->setSubscriptionToken($token);
        $gib = MemberAssignment::BYTES_PER_GIB;
        $this->plan->forceFill(['reset_mode' => ResetMode::WeeklyMonday, 'quota_gib' => 8, 'five_hour_quota_gib' => 2])->save();
        $assignment = $this->member->assignment;
        $assignment->forceFill([
            'next_reset_at' => '2026-10-18 16:00:00', 'five_hour_started_at' => now(),
            'five_hour_used_bytes' => 2 * $gib, 'download_bytes' => 3 * $gib,
        ])->save();
        $this->export('mihomo')->assertForbidden();
        $this->legacy($token)->assertForbidden();
        $this->signIn($this->member)->get('https://localhost/subscription')->assertOk()
            ->assertSee('5 小时额度已用尽')->assertViewHas('downloads', [])->assertViewHas('links', []);

        $this->travelTo(CarbonImmutable::parse('2026-10-17T17:00:00Z'));
        $this->legacy($token, ['User-Agent' => 'Clash.Meta/1.19'])->assertOk()
            ->assertHeader('Subscription-Userinfo', 'upload=200; download='.(3 * $gib).'; total='.(8 * $gib).'; expire=0');
        $assignment->forceFill(['download_bytes' => 8 * $gib])->save();
        $this->export('mihomo')->assertForbidden();
        $this->travelTo(CarbonImmutable::parse('2026-10-18T16:00:00Z'));
        $this->legacy($token, ['User-Agent' => 'Clash.Meta/1.19'])->assertOk()
            ->assertHeader('Subscription-Userinfo', 'upload=0; download=0; total='.(8 * $gib).'; expire=0');
        $this->assertSame(8 * $gib, $assignment->fresh()->download_bytes);
    }

    public function test_legacy_link_uses_the_same_credentials_entitlements_and_client_formats(): void
    {
        $token = str_repeat('a', 32);
        $other = $this->member();
        $this->setSubscriptionToken($token);
        $hy2 = $this->node(['protocol' => NodeProtocol::Hysteria2, 'connect_address' => '2001:db8::1', 'name' => '西雅图 HY2']);
        $before = $this->snapshot();

        $this->legacy($token, ['User-Agent' => 'Clash.Meta/1.19'])->assertOk()
            ->assertHeader('Subscription-Userinfo', 'upload=200; download=300; total='.MemberAssignment::BYTES_PER_GIB.'; expire=0')
            ->assertHeader('Profile-Update-Interval', '24')->assertContent($this->export('mihomo')->getContent());
        $this->get('https://localhost/s/'.$token.'?flag=sing-box', ['User-Agent' => 'Mihomo'])
            ->assertOk()->assertContent($this->export('sing-box')->getContent());

        $this->legacy($token, ['User-Agent' => 'Quantumult%20X/1.9'])->assertOk()->assertContent($this->export('qx/nodes')->getContent());
        $this->legacy($token, ['User-Agent' => 'v2rayN/7.14.0'])->assertOk()
            ->assertHeader('Subscription-Userinfo', 'upload=200; download=300; total='.MemberAssignment::BYTES_PER_GIB.'; expire=0')
            ->assertContent($this->export('v2rayn')->getContent());
        $this->legacy($token, ['User-Agent' => 'Loon/3.2'])->assertStatus(406);
        $this->legacy($token, ['User-Agent' => 'Shadowrocket/2'])->assertOk()->assertContent($this->export('shadowrocket')->getContent());
        $this->legacy($token, ['User-Agent' => 'Shadowsocks'])->assertStatus(406);
        $this->legacy($token)->assertOk()->assertSee($this->member->credential->connection_uuid, false)
            ->assertDontSee($other->credential->connection_uuid, false)->assertDontSee($token, false);

        $this->get('https://localhost/s/'.$token.'?flag=qx&types=hysteria&filter='.rawurlencode('西雅图'))
            ->assertOk()->assertSee('hysteria2=[2001:db8::1]:'.$hy2->port, false)->assertDontSee('vless=', false);
        $v2raynFiltered = $this->decodedContent('v2rayn', $this->get('https://localhost/s/'.$token.'?flag=v2rayn&types=hysteria&filter='.rawurlencode('西雅图'))->assertOk()->getContent());
        $this->assertStringContainsString('hysteria2://'.$this->member->credential->connection_uuid.'@[2001:db8::1]:'.$hy2->port.'?', $v2raynFiltered);
        $this->assertStringNotContainsString('vless://', $v2raynFiltered);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_both_link_types_revoke_the_same_token_after_rotation(): void
    {
        $token = str_repeat('b', 32);
        $url = 'https://localhost/s/'.$token;
        $this->setSubscriptionToken($token);
        $this->legacy(str_repeat('c', 32))->assertUnauthorized()->assertExactJson(['message' => 'Unauthorized']);
        $this->legacy(str_repeat('b', 48))->assertNotFound()->assertHeader('Referrer-Policy', 'no-referrer');
        $this->export('mihomo', str_repeat('b', 48))->assertUnauthorized();
        $this->export('mihomo', $token)->assertOk();
        $this->get($url.'?token='.str_repeat('c', 32))->assertOk()->assertSee($this->member->credential->connection_uuid, false);
        $this->get($url.'?flag[]=mihomo')->assertBadRequest();
        $this->get(str_replace('https:', 'http:', $url))->assertBadRequest();
        $this->get($url.'?flag=stash')->assertStatus(406);
        $this->plan->update(['quota_gib' => 0]);
        $this->get($url.'?flag=stash')->assertForbidden();
        $this->get($url)->assertForbidden();
        $this->plan->update(['quota_gib' => 1]);

        app(MemberCredentialService::class)->rotate($this->admin, $this->member, 1, 1);
        $newUuid = $this->member->fresh()->credential->connection_uuid;
        $this->get($url.'?flag=stash')->assertUnauthorized();
        $this->legacy($token)->assertUnauthorized();
        $this->export('mihomo', $token)->assertUnauthorized();
        $this->export('mihomo')->assertOk()->assertSee($newUuid, false);
        $this->legacy($this->member->fresh()->credential->subscription_token)->assertOk()->assertSee($newUuid, false);
    }

    public function test_subscription_requests_log_response_status_identity_and_safe_client_metadata(): void
    {
        $token = str_repeat('a', 32);
        $this->setSubscriptionToken($token);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::1']);
        $this->legacy($token, ['User-Agent' => 'Clash.Meta/1.19 <tag> '.$token, 'X-Forwarded-For' => '203.0.113.77'])->assertOk();
        $this->export('sing-box', null, ['User-Agent' => str_repeat('节', 520)])->assertOk();
        $this->legacy(str_repeat('f', 32))->assertUnauthorized();
        $this->get('https://localhost/s/invalid')->assertNotFound();

        $this->assertDatabaseCount('subscription_request_logs', 4);
        $this->assertDatabaseHas('subscription_request_logs', ['user_id' => $this->member->id, 'is_legacy' => true,
            'format' => 'mihomo', 'ip_address' => '2001:db8::1', 'user_agent' => 'Clash.Meta/1.19 <tag>  ', 'status' => 200]);
        $this->assertDatabaseHas('subscription_request_logs', ['user_id' => $this->member->id, 'is_legacy' => false,
            'format' => 'sing-box', 'user_agent' => str_repeat('节', 512)]);
        $this->assertDatabaseHas('subscription_request_logs', ['user_id' => null, 'is_legacy' => true, 'status' => 401]);
        $this->assertDatabaseHas('subscription_request_logs', ['user_id' => null, 'is_legacy' => true, 'status' => 404]);

        $url = 'https://localhost/operations/subscriptions?member='.$this->member->id;
        $this->signIn($this->member)->get($url)->assertForbidden();
        $this->signIn($this->admin)->get($url)->assertOk()->assertViewHas('records', fn ($records) => $records->total() === 2)
            ->assertSee('2001:db8::1')->assertSee('<tag>')->assertDontSee('<tag>', false)->assertDontSee($token, false);
    }

    public function test_disabling_plan_and_password_session_state_do_not_replace_token_authentication(): void
    {
        $other = $this->member();
        $this->signIn($other);
        $this->member->forceFill(['must_change_password' => true, 'auth_version' => 99])->save();
        $this->plan->update(['is_active' => false]);
        foreach (self::formats() as [$format]) {
            $body = $this->decodedContent($format, $this->export($format)->assertOk()->getContent());
            $this->assertStringContainsString($this->member->credential->connection_uuid, $body);
            $this->assertStringNotContainsString($other->credential->connection_uuid, $body);
            $this->get('https://localhost/api/subscriptions/'.$format)->assertUnauthorized();
        }
    }

    public function test_ciphertext_failures_are_safe_and_private_node_keys_are_never_decrypted_for_subscriptions(): void
    {
        config(['app.debug' => true]);
        $token = $this->member->credential->subscription_token;
        DB::table('nodes')->where('id', $this->node->id)->update(['reality_private_key' => 'broken', 'api_key' => 'broken']);
        DB::table('member_credentials')->where('user_id', $this->member->id)->update(['subscription_token' => 'broken']);
        foreach (self::formats() as [$format]) {
            $this->export($format, $token)->assertOk();
        }
        Log::spy();
        DB::table('member_credentials')->where('user_id', $this->member->id)->update(['connection_uuid' => 'broken']);
        foreach (self::formats() as [$format]) {
            $this->export($format, $token)->assertStatus(500)->assertExactJson(['message' => 'Internal Server Error']);
        }
        Log::shouldHaveReceived('error')->times(count(self::formats()))->with('Node API request failed', ['exception_type' => \Illuminate\Contracts\Encryption\DecryptException::class]);
    }

    public function test_requests_are_rate_limited_by_ip_across_formats_without_using_the_secret_as_a_cache_key(): void
    {
        $formats = ['mihomo', 'sing-box', 'qx', 'qx/nodes', 'v2rayn', 'shadowrocket'];
        for ($i = 0; $i < 60; $i++) {
            $this->export($formats[$i % count($formats)], str_repeat('0', 64))->assertUnauthorized();
        }
        $this->auto('Clash')->assertStatus(429)->assertHeader('Retry-After');
        $this->export('mihomo')->assertStatus(429)->assertHeader('Retry-After');
        $this->export('qx/nodes')->assertStatus(429)->assertHeader('Retry-After');
        $this->export('shadowrocket')->assertStatus(429)->assertHeader('Retry-After');
        $this->export('v2rayn')->assertStatus(429)->assertHeader('Retry-After');
        $this->assertDatabaseHas('subscription_request_logs', ['format' => 'qx-nodes', 'status' => 429]);
        $this->assertDatabaseHas('subscription_request_logs', ['format' => 'v2rayn', 'status' => 429]);
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])->export('sing-box')->assertOk();
    }

    public function test_shadowrocket_exports_rules_and_nodes_for_all_protocols_and_filters_legacy_subscriptions(): void
    {
        $this->node->update(['connect_port' => 443]);
        $hy2 = $this->node([
            'protocol' => NodeProtocol::Hysteria2, 'connect_address' => '2001:db8::1', 'sort_order' => 1,
            'name' => "西雅图 #1\nline2", 'hysteria2_ports' => '50001-54999',
            'hysteria2_obfs_password' => 'example+&#=?', 'hysteria2_up_mbps' => 100, 'hysteria2_down_mbps' => 500,
        ]);
        $any = $this->node(['protocol' => NodeProtocol::AnyTls, 'name' => 'AnyTLS 节点', 'sort_order' => 2]);
        $tuic = $this->node(['protocol' => NodeProtocol::Tuic, 'name' => 'TUIC 节点', 'sort_order' => 3]);
        $uuid = $this->member->credential->connection_uuid;
        $raw = $this->export('shadowrocket')->assertOk()->assertHeader('Profile-Update-Interval', '24')
            ->assertHeader('Subscription-Userinfo', 'upload=200; download=300; total='.MemberAssignment::BYTES_PER_GIB.'; expire=0')
            ->getContent();
        $config = Yaml::parse($raw);
        $this->assertSame('rule', $config['mode']);
        $this->assertSame(['vless', 'hysteria2', 'anytls', 'tuic'], array_column($config['proxies'], 'type'));
        $this->assertSame($this->config('mihomo')['proxies'], $config['proxies']);
        $this->assertSame($uuid, $config['proxies'][0]['uuid']);
        $this->assertSame('xtls-rprx-vision', $config['proxies'][0]['flow']);
        $this->assertSame('50001-54999', $config['proxies'][1]['ports']);
        $this->assertSame('example+&#=?', $config['proxies'][1]['obfs-password']);
        $this->assertSame($uuid, $config['proxies'][2]['password']);
        $this->assertSame($uuid, $config['proxies'][3]['uuid']);
        $this->assertSame(array_column($config['proxies'], 'name'), $config['proxy-groups'][0]['proxies']);
        $this->assertContains('IP-CIDR,192.168.0.0/16,DIRECT,no-resolve', $config['rules']);
        $this->assertSame(['GEOIP,CN,DIRECT', 'MATCH,PROXY'], array_slice($config['rules'], -2));
        $this->auto('Shadowrocket/3488')->assertOk()->assertContent($raw);
        $filtered = $this->get('https://localhost/s/'.$this->member->credential->subscription_token.'?flag=shadowrocket&types=hy2&filter='.rawurlencode('西雅图'), ['User-Agent' => 'Clash'])
            ->assertOk()->getContent();
        $legacy = Yaml::parse($filtered);
        $this->assertSame([$config['proxies'][1]], $legacy['proxies']);
        $this->assertSame([$hy2->name.' [1x]'], $legacy['proxy-groups'][0]['proxies']);
        $this->assertSame($config['rules'], $legacy['rules']);
        $this->assertDatabaseHas('subscription_request_logs', ['user_id' => $this->member->id, 'is_legacy' => true, 'format' => 'shadowrocket', 'status' => 200]);
    }

    public function test_v2rayn_exports_all_four_protocols_as_strict_base64_uris_and_logs_format(): void
    {
        $token = str_repeat('d', 32);
        $this->setSubscriptionToken($token);
        $hy2 = $this->node([
            'protocol' => NodeProtocol::Hysteria2, 'connect_address' => '2001:db8::1', 'sort_order' => 1,
            'name' => "HY2 #1\nline2",
            'hysteria2_ports' => '50001-54999',
            'hysteria2_obfs_password' => 'salamander-secret',
            'hysteria2_up_mbps' => 100,
            'hysteria2_down_mbps' => 500,
        ]);
        $anytls = $this->node(['protocol' => NodeProtocol::AnyTls, 'name' => 'AnyTLS 节点', 'sort_order' => 2]);
        $tuic = $this->node(['protocol' => NodeProtocol::Tuic, 'name' => 'TUIC 节点', 'sort_order' => 3]);
        $uuid = $this->member->credential->connection_uuid;

        $raw = $this->export('v2rayn')->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertHeader('Content-Disposition', 'attachment; filename="nanmonee-v2rayn.txt"')
            ->assertHeader('X-Subscription-Version', 'v2rayn/7.14.0')
            ->getContent();
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9+\/]+=*\z/', $raw);
        $lines = explode("\n", $this->decodedContent('v2rayn', $raw));
        $this->assertCount(4, $lines);

        $this->assertSame(
            'vless://'.$uuid.'@node.example.com:31443?encryption=none&flow=xtls-rprx-vision&security=reality&sni=www.apple.com&fp=chrome&pbk='.str_repeat('E', 43).'&sid=0123456789abcdef&type=tcp#'.rawurlencode('验收节点 [1x]'),
            $lines[0]
        );
        $this->assertSame(
            'hysteria2://'.$uuid.'@[2001:db8::1]:'.$hy2->port.'?sni=www.apple.com&insecure=0&mport=50001-54999&obfs=salamander&obfs-password=salamander-secret#'.rawurlencode("HY2 #1\nline2 [1x]"),
            $lines[1]
        );
        $this->assertSame(
            'anytls://'.$uuid.'@node.example.com:'.$anytls->port.'?sni=www.apple.com&insecure=0#'.rawurlencode('AnyTLS 节点 [1x]'),
            $lines[2]
        );
        $this->assertSame(
            'tuic://'.$uuid.':'.$uuid.'@node.example.com:'.$tuic->port.'?sni=www.apple.com&alpn=h3&congestion_control=cubic&udp_relay_mode=native&allow_insecure=0#'.rawurlencode('TUIC 节点 [1x]'),
            $lines[3]
        );

        $this->legacy($token, ['User-Agent' => 'v2rayN/7.14.0'])->assertOk()->assertContent($raw);
        $this->assertDatabaseHas('subscription_request_logs', ['user_id' => $this->member->id, 'is_legacy' => false, 'format' => 'v2rayn', 'status' => 200]);
        $this->assertDatabaseHas('subscription_request_logs', ['user_id' => $this->member->id, 'is_legacy' => true, 'format' => 'v2rayn', 'status' => 200]);
    }

    public function test_qx_node_resource_matches_the_full_profile_and_contains_only_compatible_nodes(): void
    {
        $hysteria = $this->node(['protocol' => NodeProtocol::Hysteria2, 'connect_address' => '2001:db8::1', 'name' => "HY2, tls-verification=false\n[filter_local]\u{2028}final;"]);
        $anytls = $this->node(['protocol' => NodeProtocol::AnyTls, 'name' => 'AnyTLS 节点', 'sort_order' => 1]);
        $tuic = $this->node(['protocol' => NodeProtocol::Tuic, 'name' => 'TUIC 节点']);
        $raw = $this->export('qx/nodes')->assertOk()->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertHeader('Content-Disposition', 'attachment; filename="nanmonee-qx-nodes.txt"')
            ->assertHeader('Referrer-Policy', 'no-referrer')->getContent();
        $uuid = $this->member->credential->connection_uuid;
        $this->assertCount(3, explode("\n", rtrim($raw, "\n")));
        $this->assertStringContainsString('hysteria2=[2001:db8::1]:'.$hysteria->port.', password='.$uuid.', tls-host=www.apple.com, tls-verification=true, udp-relay=true', $raw);
        $this->assertStringContainsString('anytls=node.example.com:'.$anytls->port.', password='.$uuid.', over-tls=true, tls-host=www.apple.com, tls-verification=true, udp-relay=true', $raw);
        $this->assertStringNotContainsString(', tls-verification=false', $raw);
        $this->assertStringNotContainsString($tuic->name, $raw);
        $this->assertStringNotContainsString($this->member->credential->subscription_token, $raw);
        $this->export('qx')->assertOk()->assertSee("[server_local]\n".$raw, false)
            ->assertSee('static = Nanmonee, 验收节点 [1x], HY2 tls-verification false filter_local final [1x], AnyTLS 节点 [1x]', false);
        $this->export('mihomo')->assertOk()->assertSee($tuic->name, false);

        $this->get('https://localhost/api/subscriptions/qx/nodes')->assertUnauthorized();
        $this->get('https://localhost/api/subscriptions/qx/nodes?token='.$this->member->credential->subscription_token.'&format=mihomo')->assertUnauthorized();
        $this->group->update(['is_active' => false]);
        $this->export('qx/nodes')->assertForbidden();
        $this->group->update(['is_active' => true]);
        foreach ([$this->node, $hysteria, $anytls] as $node) {
            $node->update(['is_active' => false]);
        }
        $this->export('qx')->assertConflict();
        $this->export('qx/nodes')->assertConflict();
        $this->export('sing-box')->assertOk()->assertSee($tuic->name, false);
    }

    #[DataProvider('templateFormats')]
    public function test_template_precedence_and_resets_are_scoped_by_member_and_format(SubscriptionFormat $format): void
    {
        $client = $format->value;
        $builtIn = $format->defaultTemplate();
        $selector = $client === 'qx' ? 'Nanmonee' : 'PROXY';
        $global = str_replace($selector, 'SiteDefault', $builtIn);
        $updatedGlobal = str_replace($selector, 'SiteUpdated', $builtIn);
        $personal = str_replace($selector, 'Personal', $builtIn);
        $other = $this->member();
        $otherToken = $other->credential->subscription_token;
        $token = $this->member->credential->subscription_token;
        $siteEditor = 'https://localhost/settings/subscription-templates/'.$client;
        $memberEditor = 'https://localhost/subscription/templates/'.$client;
        $otherClient = $client === 'mihomo' ? 'sing-box' : 'mihomo';
        $otherExport = $this->export($otherClient)->assertOk()->getContent();

        $this->signIn($this->admin)->get($siteEditor)->assertOk()->assertSee('全站订阅模板')->assertViewHas('body', $builtIn);
        $this->put($siteEditor, ['body' => $global])->assertRedirect($siteEditor);
        $this->signIn($this->member)->get($memberEditor)->assertOk()->assertSee('我的订阅模板')
            ->assertSee('{{nodes}}', false)->assertViewHas('body', $global)->assertDontSee($token, false);
        $this->export($client, $token)->assertOk()->assertSee('SiteDefault', false);
        $this->put($memberEditor, ['body' => $personal, 'user_id' => $other->id, 'global' => true])->assertRedirect($memberEditor);
        $this->export($client, $token)->assertOk()->assertSee('Personal', false)->assertDontSee('SiteDefault', false);
        $this->auto($client)->assertOk()->assertContent($this->export($client === 'qx' ? 'qx/nodes' : $client)->getContent());
        $this->export($client, $otherToken)->assertOk()->assertSee('SiteDefault', false)->assertDontSee('Personal', false)
            ->assertSee($other->credential->connection_uuid, false)->assertDontSee($this->member->credential->connection_uuid, false);
        $this->export($otherClient)->assertOk()->assertContent($otherExport);
        if ($client === 'qx') {
            $this->export('qx/nodes', $token)->assertOk()->assertDontSee('Personal', false)->assertDontSee('[server_local]', false);
        }

        $this->signIn($this->admin)->put($siteEditor, ['body' => $updatedGlobal])->assertRedirect($siteEditor);
        $this->assertDatabaseCount('subscription_templates', 2);
        $this->export($client, $token)->assertOk()->assertSee('Personal', false);
        $this->export($client, $otherToken)->assertOk()->assertSee('SiteUpdated', false);
        $this->signIn($this->member)->delete($memberEditor)->assertRedirect($memberEditor);
        $this->export($client, $token)->assertOk()->assertSee('SiteUpdated', false)->assertDontSee('Personal', false);
        $this->signIn($this->admin)->delete($siteEditor)->assertRedirect($siteEditor);
        $this->export($client, $token)->assertOk()->assertSee($selector, false)->assertDontSee('SiteUpdated', false);
        $this->assertDatabaseEmpty('subscription_templates');
    }

    public static function templateFormats(): array
    {
        return array_map(fn (SubscriptionFormat $format) => [$format], SubscriptionFormat::templateCases());
    }

    public function test_sing_box_template_preserves_static_group_members_and_filters_authorized_nodes(): void
    {
        $this->node->vps->update(['name' => 'gcp-oregon']);
        $us = $this->node(['name' => 'US Seattle']);
        $this->node(['name' => 'US excluded']);
        $jp = $this->node(['name' => 'JP Tokyo']);
        $unavailable = $this->node(['name' => 'US unavailable']);
        $unavailable->accessGroups()->detach();
        $template = <<<'JSON'
            {"outbounds":[
                {"tag":"direct","type":"direct"},
                {"tag":"US","type":"selector","outbounds":["direct"],"include":"^US","exclude":"excluded$"},
                {"tag":"SG","type":"urltest","outbounds":[],"include":"SG","fallback":["AU","^JP Tokyo$","direct"],"interval":"5m"},
                {"tag":"KR","type":"selector","outbounds":["direct"],"include":"KR","fallback":"direct"},
                {{nodes}}
            ]}
            JSON;
        $this->signIn($this->member)->put('https://localhost/subscription/templates/sing-box', ['body' => $template])->assertRedirect();

        $outbounds = array_column($this->config('sing-box')['outbounds'], null, 'tag');
        $this->assertSame(['tag' => 'US', 'type' => 'selector', 'outbounds' => ['direct', '🇺🇸 '.$us->name.' [1x]']], $outbounds['US']);
        $this->assertSame(['tag' => 'SG', 'type' => 'urltest', 'outbounds' => ['🇺🇸 '.$jp->name.' [1x]'], 'interval' => '5m'], $outbounds['SG']);
        $this->assertSame(['direct'], $outbounds['KR']['outbounds']);
    }

    #[DataProvider('invalidTemplates')]
    public function test_invalid_templates_are_rejected_without_replacing_saved_content(string $format, mixed $body): void
    {
        $url = 'https://localhost/subscription/templates/'.$format;
        $original = SubscriptionFormat::from($format)->defaultTemplate();
        $this->signIn($this->member)->put($url, ['body' => $original])->assertRedirect($url);
        $this->from($url)->put($url, ['body' => $body])->assertRedirect($url)->assertSessionHasErrors('body');
        $this->assertDatabaseHas('subscription_templates', ['user_id' => $this->member->id, 'format' => $format, 'body' => $original]);
        $this->get($url)->assertOk();
    }

    public static function invalidTemplates(): array
    {
        $rocket = file_get_contents(__DIR__.'/../../resources/subscriptions/shadowrocket.stub');

        return [
            'rocket missing group' => ['shadowrocket', "proxies: {{nodes}}\nrules: [\"MATCH,PROXY\"]"],
            'rocket missing rules' => ['shadowrocket', explode('rules:', $rocket)[0]],
            'rocket malformed yaml' => ['shadowrocket', "proxies: {{nodes}}\nrules: ["],
            'rocket wrong mode' => ['shadowrocket', str_replace('mode: rule', 'mode: global', $rocket)],
            'rocket missing catchall' => ['shadowrocket', str_replace('MATCH,PROXY', 'DOMAIN,example.com,DIRECT', $rocket)],
            'rocket undefined policy' => ['shadowrocket', str_replace('MATCH,PROXY', 'MATCH,NO_SUCH_POLICY', $rocket)],
            'rocket missing group members' => ['shadowrocket', str_replace('{{node_names}}', 'DIRECT', $rocket)],
            'missing nodes' => ['mihomo', 'proxies: []'],
            'duplicate nodes' => ['mihomo', "proxies: {{nodes}}\n# {{nodes}}"],
            'wrong JSON slot' => ['sing-box', '{"outbounds": [], "inbounds": [{{nodes}}]}'],
            'nested JSON slot' => ['sing-box', '{"outbounds":[{"tag":"nanmonee-template-node","outbounds":[{{nodes}}]}]}'],
            'JSON slot for one value' => ['sing-box', '{"outbounds":[{{nodes}}],"name":{{node_names}}}'],
            'invalid JSON' => ['sing-box', '{"outbounds": [{{nodes}},]}'],
            'wrong QX section' => ['qx', "[server_local]\n[filter_local]\n{{nodes}}"],
            'QX comment' => ['qx', "[server_local]\n;{{nodes}}"],
            'array input' => ['mihomo', ['proxies: {{nodes}}']],
            'NUL byte' => ['mihomo', "proxies: {{nodes}}\n# nul\0byte"],
        ];
    }

    public function test_mihomo_editor_has_yaml_enhancement_and_a_native_form_fallback(): void
    {
        $page = $this->signIn($this->member)->get('https://localhost/subscription/templates/mihomo')->assertOk();
        $document = new \DOMDocument();
        $document->loadHTML($page->getContent(), LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);

        $this->assertSame(1, $xpath->query('//textarea[@id="template-body" and @name="body" and @required and @data-template-source and @data-editor-language="yaml"]')->length);
        $this->assertSame(1, $xpath->query('//input[@type="hidden" and @name="body" and @data-template-value and @disabled]')->length);
        $this->assertSame(1, $xpath->query('//div[@data-template-editor and @hidden]')->length);

        $singBox = $this->get('https://localhost/subscription/templates/sing-box')->assertOk();
        $document->loadHTML($singBox->getContent(), LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);
        $this->assertSame(0, $xpath->query('//*[@data-template-source or @data-template-editor or @data-template-value]')->length);
        $this->assertSame(1, $xpath->query('//textarea[@id="template-body" and @name="body" and @required]')->length);
    }

    public function test_template_editor_enforces_roles_and_escapes_user_supplied_content(): void
    {
        $memberEditor = 'https://localhost/subscription/templates/mihomo';
        $siteEditor = 'https://localhost/settings/subscription-templates/mihomo';
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $this->json($method, $memberEditor)->assertUnauthorized();
            $this->json($method, $siteEditor)->assertUnauthorized();
        }
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $this->signIn($this->member)->json($method, $siteEditor)->assertForbidden();
            $this->signIn($this->admin)->json($method, $memberEditor)->assertForbidden();
        }
        $this->assertDatabaseEmpty('subscription_templates');
        $this->signIn($this->member)->get('http://localhost/subscription/templates/mihomo')->assertBadRequest();
        $this->get('https://localhost/subscription/templates/unknown')->assertNotFound();
        $this->get('https://localhost/subscription/templates/shadowrocket')->assertOk()->assertSee('data-template-source', false);
        $this->get('https://localhost/subscription/templates/v2rayn')->assertNotFound();
        $this->signIn($this->admin)->get('https://localhost/settings/subscription-templates/v2rayn')->assertNotFound();
        $this->signIn($this->member);
        $literal = '</textarea><script>alert(1)</script> {{ config("app.key") }}';
        $this->put($memberEditor, ['body' => "proxies: {{nodes}}\n# ".$literal])->assertRedirect($memberEditor);
        $this->get($memberEditor)->assertOk()->assertSee($literal)->assertDontSee($literal, false);
        $this->export('mihomo')->assertOk()->assertSee($literal, false);
    }

    public function test_self_signed_certificates_disable_verification_without_publishing_tls_material(): void
    {
        $certificate = Certificate::forceCreate([
            'name' => '自签共享证书', 'source' => 'self_signed', 'domains' => ['www.apple.com'],
            'certificate_pem' => 'PRIVATE-CERTIFICATE-MATERIAL', 'private_key_pem' => 'PRIVATE-KEY-MATERIAL',
            'status' => 'active', 'issued_at' => now(), 'expires_at' => now()->addYear(), 'revision' => 1,
        ]);
        $this->node->accessGroups()->detach();
        foreach ([NodeProtocol::Hysteria2, NodeProtocol::AnyTls, NodeProtocol::Tuic] as $protocol) {
            $this->node([
                'name' => '自签-'.$protocol->value,
                'protocol' => $protocol,
                'certificate_id' => $certificate->id,
                'tls_certificate_path' => null,
                'tls_private_key_path' => null,
            ]);
        }

        $mihomo = $this->config('mihomo');
        $this->assertCount(3, $mihomo['proxies']);
        foreach ($mihomo['proxies'] as $proxy) {
            $this->assertTrue($proxy['skip-cert-verify']);
        }
        $singBox = $this->config('sing-box');
        foreach (array_slice($singBox['outbounds'], 1) as $proxy) {
            $this->assertTrue($proxy['tls']['insecure']);
        }
        $qx = $this->export('qx')->assertOk()->getContent();
        $this->assertSame(2, substr_count($qx, 'tls-verification=false'));
        $v2raynRaw = $this->export('v2rayn')->assertOk()->getContent();
        $v2rayn = $this->decodedContent('v2rayn', $v2raynRaw);
        $this->assertCount(3, explode("\n", $v2rayn));
        $this->assertSame(2, substr_count($v2rayn, '&insecure=1'));
        $this->assertSame(1, substr_count($v2rayn, '&allow_insecure=1'));
        $this->assertStringNotContainsString('&insecure=0', $v2rayn);
        $this->assertStringNotContainsString('&allow_insecure=0', $v2rayn);
        $rocket = $this->decodedContent('shadowrocket', $this->export('shadowrocket')->assertOk()->getContent());
        $rocketNodes = Yaml::parse($rocket)['proxies'];
        $this->assertCount(3, $rocketNodes);
        foreach ($rocketNodes as $node) {
            $this->assertTrue($node['skip-cert-verify']);
            $this->assertArrayNotHasKey('obfs', $node);
            $this->assertArrayNotHasKey('ports', $node);
        }
        foreach ([$certificate->certificate_pem, $certificate->private_key_pem] as $secret) {
            $this->export('mihomo')->assertDontSee($secret, false);
            $this->export('sing-box')->assertDontSee($secret, false);
            $this->export('qx')->assertDontSee($secret, false);
            $this->assertStringNotContainsString($secret, $rocket);
            $this->assertStringNotContainsString($secret, $v2raynRaw);
            $this->assertStringNotContainsString($secret, $v2rayn);
        }
    }

    public static function formats(): array
    {
        return [
            ['mihomo', 'yaml', 'application/yaml', '1.19.32'],
            ['sing-box', 'json', 'application/json', '1.14.3'],
            ['qx', 'conf', 'text/plain', '1.9.0'],
            ['v2rayn', 'txt', 'text/plain', '7.14.0'],
            ['shadowrocket', 'yaml', 'application/yaml', '2.2.81'],
        ];
    }

    private function decodedContent(string $format, string $body): string
    {
        if ($format !== 'v2rayn') {
            return $body;
        }
        $decoded = base64_decode($body, true);
        $this->assertIsString($decoded);

        return $decoded;
    }

    private function config(string $format): array
    {
        $body = $this->export($format)->assertOk()->getContent();
        if ($format === 'sing-box') {
            return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        }
        $config = [];
        foreach (explode("\n", trim($body)) as $line) {
            [$key, $value] = explode(': ', $line, 2);
            $config[$key] = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        }

        return $config;
    }

    private function export(string $format, ?string $token = null, array $headers = [])
    {
        return $this->get('https://localhost/api/subscriptions/'.$format.'?token='.($token ?? $this->member->fresh()->credential->subscription_token), $headers);
    }

    private function legacy(string $token, array $headers = [])
    {
        return $this->get('https://localhost/s/'.$token, $headers);
    }

    private function setSubscriptionToken(string $token): void
    {
        $this->member->credential->forceFill(['subscription_token' => $token, 'subscription_token_hash' => hash('sha256', $token)])->save();
    }

    private function node(array $attributes = []): Node
    {
        $vps = Vps::query()->orderBy('id')->first() ?? $this->makeVps(['public_address' => 'node.example.com']);
        $reality = ($attributes['protocol'] ?? NodeProtocol::Vless) === NodeProtocol::Vless
            ? ['reality_public_key' => str_repeat('E', 43), 'reality_short_id' => '0123456789abcdef'] : [];
        $node = $this->makeNode(['name' => '验收节点', 'server_name' => 'www.apple.com',
            'sort_order' => 0, 'is_active' => true, ...$reality, ...$attributes], $vps);
        $node->accessGroups()->attach($this->group);

        return $node;
    }

    private function member(): User
    {
        $member = User::factory()->create();
        MemberAssignment::forceCreate([
            'user_id' => $member->id, 'plan_id' => $this->plan->id,
            'upload_bytes' => 200, 'download_bytes' => 300,
            'assigned_at' => now(), 'expires_at' => null,
        ]);
        app(MemberCredentialService::class)->create($this->admin, $member);

        return $member->fresh();
    }

    private function snapshot(): array
    {
        return DatabaseSnapshot::take(['subscription_request_logs']);
    }
}
