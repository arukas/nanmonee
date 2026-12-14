<?php

namespace Tests\Feature;

use App\Enums\NodeProtocol;
use App\Enums\ResetMode;
use App\Models\AccessGroup;
use App\Models\MemberAssignment;
use App\Models\MemberCredentialOperation;
use App\Models\Node;
use App\Models\Plan;
use App\Models\SiteResetSetting;
use App\Models\User;
use App\Models\Vps;
use App\Services\MemberCredentialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\DatabaseSnapshot;
use Tests\TestCase;

class MemberSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private User $member;
    private AccessGroup $group;
    private Node $node;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://localhost']);
        $this->admin = User::factory()->admin()->create();
        $this->member = User::factory()->create();
        app(MemberCredentialService::class)->create($this->admin, $this->member);
        $this->group = AccessGroup::create(['name' => '个人授权组', 'is_active' => true]);
        $plan = Plan::create(['name' => '独立权益', 'quota_gib' => 1, 'reset_mode' => ResetMode::Never, 'is_active' => true]);
        $plan->accessGroups()->attach($this->group);
        MemberAssignment::forceCreate([
            'user_id' => $this->member->id, 'plan_id' => $plan->id,
            'upload_bytes' => 200, 'download_bytes' => 300, 'assigned_at' => now(),
        ]);
        $this->node = $this->node();
        $this->signIn($this->member);
    }

    public function test_own_page_is_readonly_has_private_https_links_and_ignores_target_injection(): void
    {
        $other = User::factory()->create();
        app(MemberCredentialService::class)->create($this->admin, $other);
        $credential = $this->member->credential;
        $token = str_repeat('a', 32);
        $credential->forceFill(['subscription_token' => $token, 'subscription_token_hash' => hash('sha256', $token)])->save();
        $before = $this->snapshot();
        $this->get('https://localhost/help')->assertOk()->assertSee('href="https://localhost/subscription#subscription-link"', false);
        $page = $this->get('https://localhost/subscription?user_id='.$other->id.'&member_id='.$other->id)->assertOk()
            ->assertSee('订阅可用')->assertSee('我的订阅')->assertSee('Mihomo')->assertSee('sing-box')->assertSee('v2rayN')
            ->assertSee('aria-label="复制链接：通用订阅"', false)->assertSee('无法识别时返回 v2rayN 节点列表')
            ->assertDontSee('/api/subscriptions/', false)->assertDontSee('/s/'.$token, false)
            ->assertDontSee('href="https://localhost/subscription/templates/v2rayn"', false)
            ->assertSee('type="password"', false)->assertSee('readonly', false)
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', $page->headers->get('Cache-Control'));
        $this->assertFalse($page->headers->has('ETag'));
        $url = 'https://localhost/api/subscriptions?token='.$token;
        $this->assertSame(['auto' => $url], $page->viewData('links'));
        $page->assertSee('value="'.$url.'"', false);
        $this->assertSame(1, substr_count($page->getContent(), $token));
        foreach (['mihomo' => 'Clash', 'sing-box' => 'sing-box', 'qx' => 'Quantumult X', 'v2rayn' => 'Unknown'] as $format => $agent) {
            $body = $this->get($url, ['User-Agent' => $agent])->assertOk()->getContent();
            $decoded = $format === 'v2rayn' ? base64_decode($body, true) : $body;
            $this->assertIsString($decoded);
            $this->assertStringContainsString($credential->connection_uuid, $decoded);
            $this->assertStringNotContainsString($other->credential->connection_uuid, $decoded);
        }
        foreach ([$credential->connection_uuid, $credential->subscription_token_hash, $credential->getRawOriginal('subscription_token'),
            $other->credential->subscription_token, $other->credential->connection_uuid,
            $this->node->reality_private_key, $this->node->api_key, $this->node->reality_short_id] as $secret) {
            $page->assertDontSee($secret, false);
        }
        $this->assertSame($before, $this->snapshot());
        $this->get('https://localhost/usage')->assertOk()->assertSee('https://localhost/subscription', false);
    }

    public function test_subscription_domains_only_change_the_origin_of_permitted_links(): void
    {
        $url = 'https://localhost/subscription';
        $credential = $this->member->credential;
        $credential->forceFill(['subscription_formats' => ['shadowrocket', 'mihomo-age', 'sub-store'], 'substore_encrypted' => true])->save();
        $primary = $this->get($url)->assertOk()->assertDontSee('aria-label="订阅域名"', false)->viewData('links');
        $this->assertSame(['auto', 'mihomo-age', 'sub-store'], array_keys($primary));
        $setting = SiteResetSetting::findOrFail(1);
        $setting->forceFill(['subscription_domains' => ['sub.example.org', 'backup.example.org']])->save();
        $this->get($url)->assertOk()->assertViewHas('links', $primary)->assertSee('domain=backup.example.org');
        $page = $this->get($url.'?domain=backup.example.org')->assertOk()
            ->assertSee('href="https://localhost/subscription/download/shadowrocket"', false)
            ->assertDontSee('https://backup.example.org/subscription/download/', false);
        $alternate = $page->viewData('links');
        foreach ($primary as $key => $link) {
            $this->assertSame(str_replace('https://localhost/', 'https://backup.example.org/', $link), $alternate[$key]);
        }
        $this->get($alternate['auto'], ['User-Agent' => 'Shadowrocket'])->assertOk()->assertContent(
            $this->get($primary['auto'], ['User-Agent' => 'Shadowrocket'])->assertOk()->getContent()
        );
        $this->get($alternate['auto'], ['User-Agent' => 'Clash'])->assertForbidden();
        $setting->forceFill(['prefer_subscription_domain' => true])->save();
        foreach (['', '?domain=evil.example', '?domain[]=evil.example'] as $query) {
            $this->get($url.$query)->assertOk()->assertViewHas('selectedDomain', 'sub.example.org')
                ->assertDontSee('evil.example')->assertSee('https://sub.example.org/api/subscriptions?token=', false);
        }
        $this->get($url.'?domain=localhost')->assertOk()->assertViewHas('links', $primary);
        $setting->forceFill(['subscription_domains' => null, 'prefer_subscription_domain' => false])->save();
        $this->get($url.'?domain=backup.example.org')->assertOk()->assertViewHas('links', $primary)->assertDontSee('backup.example.org');
        $this->assertSame($credential->subscription_token, $credential->fresh()->subscription_token);
    }

    public function test_manual_downloads_are_session_scoped_and_match_the_original_complete_configurations(): void
    {
        $page = $this->get('https://localhost/subscription')->assertOk();
        $token = $this->member->credential->subscription_token;
        foreach (['mihomo', 'sing-box', 'qx', 'v2rayn', 'shadowrocket'] as $format) {
            $url = 'https://localhost/subscription/download/'.$format;
            $page->assertSee('href="'.$url.'"', false);
            $body = $this->get('https://localhost/api/subscriptions/'.$format.'?token='.$token)->assertOk()->getContent();
            DB::table('subscription_request_logs')->delete();
            $download = $this->get($url, ['User-Agent' => 'Mozilla/5.0'])->assertOk()->assertContent($body)
                ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertStringContainsString('no-store', $download->headers->get('Cache-Control'));
            $this->assertDatabaseHas('subscription_request_logs', ['user_id' => $this->member->id, 'format' => $format, 'is_legacy' => false]);
        }
        $this->get('http://localhost/subscription/download/mihomo')->assertBadRequest();
        $this->get('https://localhost/subscription/download/mihomo?user_id='.$this->admin->id)->assertBadRequest();
        $this->get('https://localhost/subscription/download/mihomo-age')->assertNotFound();
        $this->member->assignment->forceFill(['revoked_at' => now()])->save();
        $this->get('https://localhost/subscription/download/sing-box')->assertForbidden();
    }

    public function test_shadowrocket_respects_saved_allowlists_and_can_be_enabled_without_v2rayn(): void
    {
        $credential = $this->member->credential;
        $saved = ['mihomo', 'sing-box', 'qx', 'v2rayn'];
        $credential->forceFill(['subscription_formats' => $saved])->save();
        $subscription = 'https://localhost/subscription';
        $download = $subscription.'/download/shadowrocket';
        $agent = ['User-Agent' => 'Shadowrocket/2.2.70'];
        $page = $this->get($subscription)->assertOk()->assertSee('Shadowrocket（小火箭）')
            ->assertDontSee('value="shadowrocket" checked', false)->assertDontSee($download, false);
        $this->assertSame($saved, $credential->fresh()->subscription_formats);
        $auto = $page->viewData('links')['auto'];
        $this->get($auto, $agent)->assertForbidden();
        $this->get($download)->assertForbidden();

        $this->put($subscription.'/settings', [
            'formats' => ['shadowrocket'], 'substore_mode' => 'plain', 'settings_version' => 0,
        ])->assertSessionHasNoErrors();
        $this->assertSame(['shadowrocket'], $credential->fresh()->subscription_formats);
        $page = $this->get($subscription)->assertOk()->assertSee($download, false)
            ->assertDontSee($subscription.'/download/v2rayn', false)->assertSee($subscription.'/templates/shadowrocket', false)->assertSee('小火箭请在');
        $this->assertSame(['auto' => $auto], $page->viewData('links'));
        $body = $this->get($auto, $agent)->assertOk()->getContent();
        $this->get($download)->assertOk()->assertContent($body)->assertDownload('nanmonee-shadowrocket.yaml')
            ->assertSee('GEOIP,CN,DIRECT')->assertSee('MATCH,PROXY')->assertSee($credential->connection_uuid, false);
        $this->get($auto, ['User-Agent' => 'Unknown'])->assertForbidden();
    }

    public function test_enabled_channels_control_native_and_legacy_downloads_and_scoped_tokens(): void
    {
        $credential = $this->member->credential;
        $token = $credential->subscription_token;
        $settings = 'https://localhost/subscription/settings';
        $options = ['formats' => ['mihomo-age', 'sub-store'], 'substore_mode' => 'age', 'settings_version' => 0];
        $this->put($settings, $options)->assertSessionHasErrors('age_public_key');
        $this->put($settings, [...$options, 'age_public_key' => 'age1'.str_repeat('q', 58)])->assertSessionHasErrors('age_public_key');

        $pair = (new Process(['/usr/bin/age-keygen']))->mustRun()->getOutput();
        preg_match('/^# public key: (age1\w+)$/m', $pair, $public);
        $options['age_public_key'] = $public[1];
        $plain = $this->get('https://localhost/api/subscriptions/mihomo?token='.$token)->assertOk()->getContent();
        $this->put($settings, $options)->assertSessionHasNoErrors();
        $this->put($settings, [...$options, 'formats' => ['mihomo']])->assertSessionHasErrors('settings_version');
        $page = $this->get('https://localhost/subscription')->assertOk();
        $links = $page->viewData('links');
        $this->assertSame(['mihomo-age', 'sub-store'], array_keys($links));
        $page->assertDontSee(trim(last(explode("\n", trim($pair)))), false)
            ->assertDontSee($token, false)->assertDontSee('id="link-auto"', false)->assertDontSee('手动下载配置');
        $this->get('https://localhost/subscription/download/mihomo')->assertForbidden();
        foreach (['mihomo', 'sing-box', 'qx', 'qx/nodes', 'v2rayn', 'shadowrocket'] as $path) {
            $this->get('https://localhost/api/subscriptions/'.$path.'?token='.$token)->assertForbidden();
        }
        foreach (['clash', 'sing-box', 'qx', 'v2rayn', 'shadowrocket'] as $flag) {
            $this->get('https://localhost/s/'.$token.'?flag='.$flag)->assertForbidden();
        }
        $identity = tempnam(sys_get_temp_dir(), 'age-test-');
        try {
            file_put_contents($identity, $pair);
            foreach ($links as $channel => $url) {
                $body = $this->get($url)->assertOk()->assertSee('-----BEGIN AGE ENCRYPTED FILE-----', false)
                    ->assertDontSee($credential->connection_uuid, false)->getContent();
                $decrypted = (new Process(['/usr/bin/age', '-d', '-i', $identity], input: $body))->mustRun()->getOutput();
                $this->assertStringContainsString('"name":"本人节点 [1x]"', $decrypted);
                if ($channel === 'mihomo-age') {
                    $this->assertSame($plain, $decrypted);
                } else {
                    $this->assertStringStartsWith('proxies: [', $decrypted);
                    $this->assertStringContainsString($credential->connection_uuid, $decrypted);
                    $this->assertStringNotContainsString('proxy-groups:', $decrypted);
                }
                $this->get(str_replace($channel.'/'.$credential->id, 'mihomo', $url))->assertUnauthorized();
            }
        } finally {
            unlink($identity);
        }
        $this->put($settings, [...$options, 'formats' => ['sub-store', 'qx'], 'settings_version' => 1, 'substore_mode' => 'plain'])
            ->assertSessionHasNoErrors();
        $this->get($links['sub-store'])->assertUnauthorized();
        $this->get($links['mihomo-age'])->assertForbidden();
        $page = $this->get('https://localhost/subscription')->assertOk()->assertSee('v2rayN 已关闭');
        $this->assertSame(['auto'], array_keys($page->viewData('links')));
        $plainLink = $page->viewData('links')['auto'];
        $this->get($plainLink, ['User-Agent' => 'Sub-Store'])->assertOk()->assertSee($credential->connection_uuid, false);
        $this->get($plainLink, ['User-Agent' => 'Unknown'])->assertForbidden();
        $legacySubstore = route('subscriptions.scoped', ['channel' => 'sub-store', 'credentialId' => $credential->id,
            'token' => $credential->fresh()->channelToken('sub-store')]);
        $this->get($legacySubstore)->assertOk()->assertSee('proxies:', false);
        $this->get('https://localhost/api/subscriptions/qx/nodes?token='.$token)->assertOk();
        $this->rotate()->assertSessionHasNoErrors();
        $this->get($plainLink)->assertUnauthorized();
        $this->get($legacySubstore)->assertUnauthorized();
        $this->assertSame($public[1], $credential->fresh()->age_public_key);
    }

    public function test_disabling_every_format_and_private_key_validation_are_member_scoped(): void
    {
        $credential = $this->member->credential;
        $other = User::factory()->create();
        app(MemberCredentialService::class)->create($this->admin, $other);
        $settings = ['substore_mode' => 'plain', 'settings_version' => 0, 'user_id' => $other->id];
        $this->put('https://localhost/subscription/settings', [...$settings, 'age_public_key' => 'AGE-SECRET-KEY-1SECRET'])
            ->assertSessionHasErrors('age_public_key')->assertSessionMissing('_old_input.age_public_key');
        $this->put('http://localhost/subscription/settings', $settings)->assertBadRequest();
        $this->put('https://localhost/subscription/settings', $settings)->assertSessionHasNoErrors();
        $this->assertSame([], $credential->fresh()->subscription_formats);
        $this->assertNull($other->credential->subscription_formats);
        $this->get('https://localhost/subscription')->assertViewHas('links', []);
    }

    public function test_plain_substore_is_available_with_all_other_formats_disabled(): void
    {
        $this->member->credential->forceFill(['subscription_formats' => ['sub-store']])->save();
        $page = $this->get('https://localhost/subscription')->assertOk()->assertSee('通用订阅链接')
            ->assertDontSee('手动下载配置')->assertDontSee('/api/subscriptions/sub-store/', false);
        $url = $page->viewData('links')['auto'];
        $this->get($url, ['User-Agent' => 'Sub-Store'])->assertOk()->assertSee('proxies:', false);
        $this->get($url, ['User-Agent' => 'Mihomo'])->assertForbidden();
    }

    public function test_qx_availability_is_explained_when_only_tuic_is_authorized(): void
    {
        $this->node->update(['is_active' => false]);
        $this->node(['protocol' => NodeProtocol::Tuic]);
        $this->get('https://localhost/subscription')->assertOk()
            ->assertViewHas('links', fn ($links) => array_keys($links) === ['auto'])
            ->assertDontSee('/subscription/download/qx', false)
            ->assertSee('当前授权节点中没有 Quantumult X 支持的协议')
            ->assertDontSee('id="link-qx"', false)->assertDontSee('id="link-qx-nodes"', false);
        $this->member->credential->forceFill(['subscription_formats' => ['qx']])->save();
        $this->get('https://localhost/subscription')->assertOk()->assertSee('暂无兼容节点')
            ->assertViewHas('links', [])->assertDontSee($this->member->credential->subscription_token, false);
    }

    public function test_node_list_shows_availability_and_multipliers_without_server_addresses(): void
    {
        $this->node->forceFill(['sort_order' => 1, 'traffic_multiplier' => '0.50', 'last_seen_at' => now()->subSeconds(181)])->save();
        $first = $this->node([
            'name' => '<script>"节点"</script>', 'connect_address' => '2001:db8::1', 'port' => 31443,
            'traffic_multiplier' => '1.25', 'last_seen_at' => now(),
        ]);
        $disabled = $this->node(['name' => '停用节点', 'is_active' => false]);
        $other = $this->node(['name' => '另一组节点']);
        $other->accessGroups()->detach();
        $page = $this->get('https://localhost/subscription')->assertOk()
            ->assertSee($first->name.' [1.25x]')->assertSee($this->node->name.' [0.5x]')->assertSee('在线（通信）')->assertSee('离线（超时）')
            ->assertSee('1.25 倍')->assertSee('0.50 倍')
            ->assertDontSee($first->name, false)->assertDontSee($disabled->name)->assertDontSee($other->name)
            ->assertDontSee('连接地址')->assertDontSee('2001:db8::1')->assertDontSee('node.example.com');
        $this->assertSame([$first->id, $this->node->id], $page->viewData('nodes')->modelKeys());
    }

    public function test_both_inherited_and_independent_addresses_show_the_current_host_specs(): void
    {
        $vps = $this->node->vps;
        $this->node(['connect_address' => 'relay.example.com']);
        $this->get('https://localhost/subscription')->assertOk()->assertDontSee('所属 VPS：');
        $vps->update(['unicom_route' => '9929', 'ingress_mbps' => 1000, 'egress_mbps' => 1000]);
        $page = $this->get('https://localhost/subscription')->assertOk()->assertDontSee('relay.example.com');
        $this->assertSame(2, substr_count($page->getContent(), '所属 VPS：联通 9929 · 整机带宽 1 Gbps'));
        $vps->update(['unicom_route' => '绕路', 'ingress_mbps' => null]);
        $this->get('https://localhost/subscription')->assertOk()->assertSee('联通 绕路 · 整机出站 1 Gbps')->assertDontSee('联通 9929');
    }

    public function test_node_list_displays_local_protocol_logos(): void
    {
        foreach (NodeProtocol::cases() as $protocol) {
            if ($protocol !== NodeProtocol::Vless) {
                $this->node(['name' => $protocol->label(), 'protocol' => $protocol]);
            }
        }
        $page = $this->get('https://localhost/subscription')->assertOk();
        $document = new \DOMDocument();
        $document->loadHTML($page->getContent(), LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);

        foreach (NodeProtocol::cases() as $protocol) {
            $extension = $protocol === NodeProtocol::Vless ? 'png' : 'svg';
            $file = $protocol->value.'.'.$extension;
            $src = 'https://localhost/images/protocols/'.$file;
            $this->assertSame(1, $xpath->query('//img[contains(@class, "protocol-logo") and @src="'.$src.'" and @alt="" and @aria-hidden="true" and @width="32" and @height="32"]')->length);
            $page->assertSee($protocol->label());
            $this->assertFileExists(public_path('images/protocols/'.$file));
        }
    }

    #[DataProvider('unavailableAssignments')]
    public function test_unavailable_entitlements_explain_why_without_exposing_download_links(array $attributes, string $status): void
    {
        if (array_key_exists('quota_gib', $attributes)) {
            $this->member->assignment->plan->update(['quota_gib' => $attributes['quota_gib']]);
            unset($attributes['quota_gib']);
        }
        $this->member->assignment->forceFill($attributes)->save();
        $this->get('https://localhost/subscription')->assertOk()->assertSee($status)
            ->assertDontSee($this->member->credential->subscription_token, false)->assertViewHas('links', [])
            ->assertViewHas('nodes', fn ($nodes) => $nodes->isEmpty());
    }

    public static function unavailableAssignments(): array
    {
        return [
            'revoked' => [['revoked_at' => '2020-01-01'], '分配已撤销'],
            'expired' => [['expires_at' => '2020-01-01'], '分配已到期'],
            'exhausted' => [['upload_bytes' => MemberAssignment::BYTES_PER_GIB - 300], '额度已用尽'],
            'over quota' => [['quota_gib' => 0], '额度已用尽'],
        ];
    }

    public function test_unassigned_missing_credentials_and_empty_groups_are_readonly_empty_states(): void
    {
        $credential = $this->member->credential;
        $this->group->update(['is_active' => false]);
        $this->get('https://localhost/subscription')->assertOk()->assertSee('暂无可用节点')->assertViewHas('links', []);
        $this->group->update(['is_active' => true]);
        DB::table('member_credential_operations')->delete();
        $credential->delete();
        $before = $this->snapshot();
        $this->get('https://localhost/subscription')->assertOk()->assertSee('访问凭证尚未准备')->assertViewHas('links', []);
        $this->rotate()->assertSessionHasErrors('version');
        $this->assertSame($before, $this->snapshot());
        $this->member->assignment->delete();
        $this->get('https://localhost/subscription')->assertOk()->assertSee('未分配套餐');
    }

    public function test_recovery_and_unlimited_quota_restore_links(): void
    {
        $this->member->assignment->plan->update(['quota_gib' => null]);
        $this->node->update(['is_active' => false]);
        $this->get('https://localhost/subscription')->assertOk()->assertSee('暂无可用节点');
        $this->node->update(['is_active' => true]);
        $this->get('https://localhost/subscription')->assertOk()->assertSee('订阅可用');
    }

    public function test_member_can_reset_own_credentials_with_self_audit_and_replay_protection_even_while_paused(): void
    {
        $other = User::factory()->create();
        app(MemberCredentialService::class)->create($this->admin, $other);
        $otherBefore = $other->credential->getAttributes();
        $this->member->assignment->forceFill(['revoked_at' => now()])->save();
        $assignmentBefore = $this->member->assignment->getAttributes();
        $old = $this->member->credential;
        $url = 'https://localhost/api/subscriptions/mihomo?token='.$old->subscription_token;
        $this->rotate(['user_id' => $other->id, 'actor_id' => $this->admin->id, 'connection_uuid' => 'injected', 'subscription_token' => 'injected'])
            ->assertRedirect('https://localhost/subscription')
            ->assertSessionHas('status', fn ($text) => str_contains($text, '旧链接立即失效') && str_contains($text, '通信故障会延迟生效'));
        $new = $this->member->fresh()->credential;
        $this->assertNotSame($old->connection_uuid, $new->connection_uuid);
        $this->assertNotSame($old->subscription_token, $new->subscription_token);
        $this->assertSame($otherBefore, $other->credential->fresh()->getAttributes());
        $this->assertSame($assignmentBefore, $this->member->assignment->fresh()->getAttributes());
        $operation = MemberCredentialOperation::latest('id')->first();
        $this->assertSame($this->member->id, $operation->actor_id);
        $this->assertSame('credentials_reset', $operation->action);
        $this->assertStringNotContainsString($new->subscription_token, $operation->toJson());
        $this->get($url)->assertUnauthorized();
        $before = $this->snapshot();
        $this->rotate()->assertSessionHasErrors('version');
        $this->assertSame($before, $this->snapshot());
        $this->member->assignment->forceFill(['revoked_at' => null])->save();
        $link = $this->get('https://localhost/subscription')->assertOk()->viewData('links')['auto'];
        $decoded = base64_decode($this->get($link)->assertOk()->getContent(), true);
        $this->assertIsString($decoded);
        $this->assertStringContainsString($new->connection_uuid, $decoded);
        $this->assertStringNotContainsString($old->connection_uuid, $decoded);
    }

    #[DataProvider('invalidRotations')]
    public function test_rotations_require_explicit_confirmation_and_a_current_bounded_version(array $data): void
    {
        $before = $this->snapshot();
        $this->put('https://localhost/subscription/reset', $data)->assertSessionHasErrors();
        $this->assertSame($before, $this->snapshot());
    }

    public static function invalidRotations(): array
    {
        return MemberCredentialTest::invalidRotations();
    }

    #[DataProvider('deniedActors')]
    public function test_session_role_guards_cover_page_and_rotations(string $state, int $status): void
    {
        foreach ([['GET', '/subscription'], ['GET', '/subscription/download/mihomo'], ['PUT', '/subscription/reset']] as [$method, $path]) {
            if ($state !== 'guest') {
                $actor = $state === 'admin' ? $this->admin : $this->member;
                $actor->forceFill(['is_active' => $state !== 'disabled'])->save();
                $this->signIn($actor);
                if ($state === 'stale') {
                    $this->withSession(['auth_version' => $actor->auth_version + 1]);
                }
            } else {
                auth()->logout();
            }
            $this->json($method, 'https://localhost'.$path, ['subscription_version' => 1, 'connection_version' => 1, 'confirm_rotation' => 1])->assertStatus($status);
        }
        $this->assertDatabaseCount('member_credential_operations', 1);
        $this->assertDatabaseCount('member_credentials', 1);
    }

    public static function deniedActors(): array
    {
        return [['guest', 401], ['admin', 403], ['disabled', 401], ['stale', 401]];
    }

    public function test_https_method_old_routes_and_sensitive_validation_input_are_safe(): void
    {
        $before = $this->snapshot();
        $this->get('http://localhost/subscription')->assertBadRequest();
        $this->put('http://localhost/subscription/reset', ['subscription_version' => 1, 'connection_version' => 1, 'confirm_rotation' => 1])->assertBadRequest();
        $this->post('https://localhost/subscription')->assertStatus(405);
        foreach (['subscription', 'connection'] as $kind) {
            $this->put('https://localhost/subscription/'.$kind, ['version' => 1, 'confirm_rotation' => 1])->assertNotFound();
        }
        $this->put('https://localhost/subscription/reset', ['connection_uuid' => 'secret', 'subscription_token' => 'secret', 'subscription_token_hash' => 'secret', 'token' => 'secret'])
            ->assertSessionHasErrors()->assertSessionMissing('_old_input.connection_uuid')->assertSessionMissing('_old_input.subscription_token')
            ->assertSessionMissing('_old_input.subscription_token_hash')->assertSessionMissing('_old_input.token');
        $this->assertSame($before, $this->snapshot());
    }

    public function test_rotation_rate_limit_is_per_member(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->put('https://localhost/subscription/reset', [])->assertSessionHasErrors();
        }
        $this->rotate()->assertStatus(429);
        $this->assertDatabaseCount('member_credential_operations', 1);
        $other = User::factory()->create();
        app(MemberCredentialService::class)->create($this->admin, $other);
        $this->signIn($other);
        $this->rotate()->assertRedirect();
    }

    public function test_self_rotation_audit_failure_rolls_back_the_secret_and_versions(): void
    {
        $before = $this->snapshot();
        MemberCredentialOperation::creating(fn () => throw new RuntimeException('Audit unavailable'));
        $this->withoutExceptionHandling();
        try {
            $this->rotate();
            $this->fail('Audit failure must roll back rotation.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit unavailable', $exception->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_subscription_layout_has_one_plain_link_and_collapsed_manual_downloads_and_settings(): void
    {
        $page = $this->get('https://localhost/subscription')->assertOk();
        $document = new \DOMDocument();
        $document->loadHTML($page->getContent(), LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);

        $this->assertSame(1, $xpath->query('//*[@data-subscription-link]')->length);
        $this->assertSame(1, $xpath->query('//*[@id="subscription-link"]//input[@id="link-auto" and @type="password" and @readonly]')->length);
        $this->assertSame(1, $xpath->query('//*[@data-copy-link]')->length);
        $this->assertSame(5, $xpath->query('//details[not(@open)]//a[@download]')->length);
        $this->assertSame(1, $xpath->query('//input[@name="formats[]" and @value="shadowrocket" and @checked]')->length);
        $this->assertSame(1, $xpath->query('//details[not(@open)]//form[@data-age-settings]')->length);
        $this->assertSame(1, $xpath->query('//details[contains(@class, "advanced-operations") and not(@open)]/summary')->length);
        $this->assertSame(1, $xpath->query('//details[contains(@class, "advanced-operations")]//form')->length);
        $this->assertSame(0, $xpath->query('//td[@data-label="连接地址"]')->length);
        $this->assertSame(1, $xpath->query('//td[@data-label="类型"]')->length);
        $this->assertSame(1, $xpath->query('//td[@data-label="可用性"]')->length);
        $this->assertSame(1, $xpath->query('//td[@data-label="流量倍率"]')->length);

        $this->followingRedirects();
        $invalid = $this->rotate(['confirm_rotation' => 0])->assertOk();
        $document->loadHTML($invalid->getContent(), LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);
        $this->assertSame(1, $xpath->query('//details[contains(@class, "advanced-operations") and @open]')->length);
    }

    private function rotate(array $extra = [])
    {
        return $this->put('https://localhost/subscription/reset', ['subscription_version' => 1, 'connection_version' => 1, 'confirm_rotation' => 1, ...$extra]);
    }

    private function snapshot(): array
    {
        return DatabaseSnapshot::take(['subscription_request_logs']);
    }

    private function node(array $attributes = []): Node
    {
        $vps = Vps::query()->orderBy('id')->first() ?? $this->makeVps(['public_address' => 'node.example.com']);
        $node = $this->makeNode(['name' => '本人节点', 'server_name' => 'www.apple.com',
            'sort_order' => 0, 'is_active' => true, ...$attributes], $vps);
        $node->accessGroups()->attach($this->group);

        return $node;
    }
}
