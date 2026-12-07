<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\AccessGroup;
use App\Models\MemberAssignment;
use App\Models\MemberCredential;
use App\Models\Node;
use App\Models\Plan;
use App\Models\User;
use App\Models\Vps;
use App\Models\VpsOperation;
use App\Services\VpsUnlock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class VpsUnlockTest extends TestCase
{
    use RefreshDatabase;

    public function test_handshake_records_optional_unlock_capability_without_breaking_legacy_agents(): void
    {
        $node = $this->makeNode(['is_active' => true]);

        // Legacy agent omits unlock_protocol and still succeeds with unchanged response keys.
        $legacy = $this->handshake($node);
        $legacy->assertOk();
        $this->assertSame(['websocket', 'settings', 'reporting', 'authorization'], array_keys($legacy->json()));
        $this->assertNull($node->fresh()->unlock_protocol);

        // New agent advertises nanmonee-unlock-v1.
        $modern = $this->handshake($node, ['unlock_protocol' => VpsUnlock::PROTOCOL]);
        $modern->assertOk();
        $this->assertSame(['websocket', 'settings', 'reporting', 'authorization'], array_keys($modern->json()));
        $this->assertSame(VpsUnlock::PROTOCOL, $node->fresh()->unlock_protocol);

        // Downgrading back to a legacy agent clears unlock_protocol.
        $this->handshake($node)->assertOk();
        $this->assertNull($node->fresh()->unlock_protocol);

        // Unknown unlock protocol is rejected with 409.
        $this->handshake($node, ['unlock_protocol' => 'nanmonee-unlock-v99'])->assertStatus(409);
    }

    public function test_only_one_online_representative_node_per_vps_receives_the_unlock_task(): void
    {
        $vps = $this->makeVps(['public_address' => 'unlock-multi.example.com']);
        $first = $this->makeNode([
            'is_active' => true,
            'unlock_protocol' => VpsUnlock::PROTOCOL,
            'last_seen_at' => now(),
        ], $vps);
        $second = $this->makeNode([
            'is_active' => true,
            'unlock_protocol' => VpsUnlock::PROTOCOL,
            'last_seen_at' => now(),
        ], $vps);

        $firstTask = $this->fetchTask($first)->assertOk()->json();
        $this->assertTrue($firstTask['should_run']);
        $this->assertSame(VpsUnlock::PROTOCOL, $firstTask['protocol']);
        $this->assertSame(array_keys(VpsUnlock::services()), $firstTask['services']);
        $this->assertSame(['ipv4', 'ipv6'], $firstTask['families']);

        // Sibling node on the same VPS skips probing.
        $secondTask = $this->fetchTask($second)->assertOk()->json();
        $this->assertFalse($secondTask['should_run']);

        // When the first node goes offline, the second node becomes representative.
        Node::query()->whereKey($first->id)->toBase()->update(['last_seen_at' => now()->subMinutes(10)]);
        $failoverTask = $this->fetchTask($second)->assertOk()->json();
        $this->assertTrue($failoverTask['should_run']);
    }

    public function test_unlock_report_stores_snapshot_rejects_stale_and_enforces_schedule_and_manual_refresh(): void
    {
        $admin = $this->makeUser(true);
        $vps = $this->makeVps(['name' => '东京直连 01', 'public_address' => 'tokyo-unlock.example.com']);
        $node = $this->makeNode([
            'name' => 'JP-VLESS-01',
            'is_active' => true,
            'unlock_protocol' => VpsUnlock::PROTOCOL,
            'last_seen_at' => now(),
        ], $vps);

        $sampledAt = now()->subSeconds(10)->timestamp;
        $this->submitReport($node, ['sampled_at' => $sampledAt])
            ->assertOk()
            ->assertJson(['accepted' => true, 'reason' => null]);

        $vps->refresh();
        $this->assertNotNull($vps->unlock_checked_at);
        $this->assertSame($sampledAt, $vps->unlock_checked_at->timestamp);
        $this->assertSame('1.1.1.1', $vps->unlock_snapshot['egress_ipv4']);
        $this->assertSame('CN', $vps->unlock_snapshot['services']['google']['ipv4']['region']);
        $this->assertSame('US', $vps->unlock_snapshot['services']['facebook']['ipv4']['region']);

        // Delayed older sample does not overwrite newer data.
        $this->submitReport($node, [
            'sampled_at' => $sampledAt - 60,
            'egress_ipv4' => '8.8.8.8',
        ])->assertOk()->assertJson(['accepted' => false, 'reason' => 'stale_sample']);
        $this->assertSame('1.1.1.1', $vps->fresh()->unlock_snapshot['egress_ipv4']);

        // Right after reporting, no new task is due.
        $this->assertFalse($this->fetchTask($node)->assertOk()->json('should_run'));

        // Admin triggers manual refresh; cooldown blocks immediate repeat.
        $this->signIn($admin)
            ->post(route('vps.unlock.refresh', $vps))
            ->assertRedirect(route('vps.show', $vps).'#unlock')
            ->assertSessionHas('status');

        $this->assertSame(1, VpsOperation::where('vps_id', $vps->id)->where('action', 'unlock_check_requested')->count());
        $this->assertTrue($vps->fresh()->hasPendingUnlockCheck());

        // Representative node immediately sees the manual request as due.
        $manualTask = $this->fetchTask($node)->assertOk()->json();
        $this->assertTrue($manualTask['should_run']);
        $this->assertStringStartsWith('req:', $manualTask['task_id']);

        // Cooldown prevents a second audit row within 5 minutes.
        $this->signIn($admin)
            ->post(route('vps.unlock.refresh', $vps))
            ->assertRedirect(route('vps.show', $vps).'#unlock');
        $this->assertSame(1, VpsOperation::where('vps_id', $vps->id)->where('action', 'unlock_check_requested')->count());

        // After reporting a newer timestamp, pending state clears.
        $this->submitReport($node, ['sampled_at' => now()->addSeconds(2)->timestamp])->assertOk()->assertJson(['accepted' => true]);
        $this->assertFalse($vps->fresh()->hasPendingUnlockCheck());
        $this->assertFalse($this->fetchTask($node)->assertOk()->json('should_run'));

        // After the 6-hour interval passes, auto check becomes due again.
        Vps::query()->whereKey($vps->id)->toBase()->update([
            'unlock_checked_at' => now()->subHours(7)->format('Y-m-d H:i:s'),
            'unlock_check_requested_at' => now()->subHours(8)->format('Y-m-d H:i:s'),
        ]);
        $autoTask = $this->fetchTask($node)->assertOk()->json();
        $this->assertTrue($autoTask['should_run']);
        $this->assertStringStartsWith('due:', $autoTask['task_id']);
    }

    public function test_unlock_report_validates_payload_strictly(): void
    {
        $node = $this->makeNode(['is_active' => true, 'unlock_protocol' => VpsUnlock::PROTOCOL]);

        // Private egress IP rejected.
        $this->submitReport($node, ['egress_ipv4' => '10.0.0.1'])->assertStatus(422);
        // Unknown service key rejected.
        $services = $this->sampleServices();
        $services['unknown_service'] = ['ipv4' => ['status' => 'unlocked', 'region' => 'US', 'detail' => null], 'ipv6' => null];
        $this->submitReport($node, ['services' => $services])->assertStatus(422);
        // Invalid region format rejected.
        $badRegion = $this->sampleServices();
        $badRegion['google']['ipv4']['region'] = 'usa';
        $this->submitReport($node, ['services' => $badRegion])->assertStatus(422);
        // Invalid status rejected.
        $badStatus = $this->sampleServices();
        $badStatus['google']['ipv4']['status'] = 'maybe';
        $this->submitReport($node, ['services' => $badStatus])->assertStatus(422);
        // Sampled timestamp too old rejected.
        $this->submitReport($node, ['sampled_at' => now()->subHours(2)->timestamp])->assertStatus(422);
    }

    public function test_changing_vps_public_address_clears_unlock_snapshot(): void
    {
        $admin = $this->makeUser(true);
        $vps = $this->makeVps(['public_address' => 'before.example.com']);
        $node = $this->makeNode(['is_active' => true, 'unlock_protocol' => VpsUnlock::PROTOCOL, 'last_seen_at' => now()], $vps);
        $this->submitReport($node)->assertOk();
        $this->assertNotNull($vps->fresh()->unlock_snapshot);

        $this->signIn($admin)->put(route('vps.update', $vps), [
            'name' => $vps->name,
            'public_address' => 'after.example.com',
            'notes' => '',
        ])->assertRedirect(route('vps.show', $vps));

        $vps->refresh();
        $this->assertNull($vps->unlock_snapshot);
        $this->assertNull($vps->unlock_checked_at);
        $this->assertNull($vps->unlock_check_requested_at);
    }

    public function test_admin_sees_full_unlock_on_vps_and_node_pages_while_member_subscription_sees_only_five_services(): void
    {
        $admin = $this->makeUser(true);
        $member = $this->makeUser(false);

        $vps = $this->makeVps(['name' => 'SecretHost-TYO-99', 'public_address' => 'secret-tyo.example.com']);
        $node = $this->makeNode([
            'name' => '东京精品节点',
            'is_active' => true,
            'unlock_protocol' => VpsUnlock::PROTOCOL,
            'last_seen_at' => now(),
        ], $vps);

        $this->submitReport($node)->assertOk();

        // Admin VPS detail page shows all 14 services, egress IP, reporter, and last check time.
        $vpsPage = $this->signIn($admin)->get(route('vps.show', $vps))->assertOk();
        $vpsPage->assertSee('服务解锁与地区判断')
            ->assertSee('最后检测：')
            ->assertSee('1.1.1.1')
            ->assertSee('CN · 送中')
            ->assertSee('Claude Code')
            ->assertSee('Amazon Prime Video')
            ->assertSee('Instagram')
            ->assertSee('X (Twitter)')
            ->assertSee('Netflix')
            ->assertSee('data-tooltip="Instagram 触发限流"', false)
            ->assertDontSee('unlock-detail')
            ->assertDontSee('地区支持（网页需浏览器验证）');

        // Admin node edit/detail page also shows parent VPS unlock data and last check time.
        $nodePage = $this->signIn($admin)->get(route('nodes.edit', $node))->assertOk();
        $nodePage->assertSee('所属 VPS 服务解锁与地区判断')
            ->assertSee('最后检测：')
            ->assertSee('Claude Code')
            ->assertSee('Amazon Prime Video')
            ->assertSee('CN · 送中')
            ->assertSee('data-tooltip="Instagram 触发限流"', false)
            ->assertDontSee('unlock-detail')
            ->assertDontSee('地区支持（网页需浏览器验证）')
            ->assertSee('前往 VPS 立即检测');

        // Grant member access to this node and check /subscription.
        $group = AccessGroup::create(['name' => '默认组', 'is_active' => true]);
        $plan = Plan::create(['name' => '共享套餐', 'quota_gib' => 100, 'reset_mode' => ResetMode::MonthlyFirstDay, 'is_active' => true]);
        $plan->accessGroups()->attach($group->id);
        $node->accessGroups()->attach($group->id);

        MemberAssignment::forceCreate([
            'user_id' => $member->id,
            'plan_id' => $plan->id,
            'upload_bytes' => 0,
            'download_bytes' => 0,
            'assigned_at' => now(),
        ]);
        MemberCredential::forceCreate([
            'user_id' => $member->id,
            'connection_uuid' => '11111111-1111-4111-8111-111111111111',
            'subscription_token' => bin2hex(random_bytes(32)),
            'subscription_token_hash' => hash('sha256', bin2hex(random_bytes(16))),
            'connection_version' => 1,
            'subscription_version' => 1,
            'connection_rotated_at' => now(),
            'subscription_rotated_at' => now(),
        ]);

        $subPage = $this->signIn($member)->get('https://localhost/subscription')->assertOk();
        $subPage->assertSee('服务解锁')
            ->assertSee('Google · CN 送中')
            ->assertSee('Facebook · US')
            ->assertSee('TikTok · JP')
            ->assertSee('OpenAI · US')
            ->assertSee('Gemini · US')
            ->assertSee('最后检测：')
            // Must NOT leak admin-only fields or non-member services.
            ->assertDontSee('1.1.1.1')
            ->assertDontSee('SecretHost-TYO-99')
            ->assertDontSee('secret-tyo.example.com')
            ->assertDontSee('Amazon Prime Video')
            ->assertDontSee('Prime Video')
            ->assertDontSee('Netflix')
            ->assertDontSee('Disney+');

        // Non-admin cannot trigger manual unlock refresh.
        $this->signIn($member)->post(route('vps.unlock.refresh', $vps))->assertForbidden();
    }

    private function makeUser(bool $isAdmin): User
    {
        return User::forceCreate([
            'name' => $isAdmin ? '管理员' : '成员',
            'username' => ($isAdmin ? 'admin' : 'member').'_'.bin2hex(random_bytes(4)),
            'password' => Hash::make('Password123!'),
            'is_admin' => $isAdmin,
            'is_active' => true,
            'must_change_password' => false,
            'auth_version' => 1,
        ]);
    }

    private function handshake(Node $node, array $extra = []): TestResponse
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$node->api_key,
            'X-Nanmonee-Node-Id' => (string) $node->id,
        ])->postJson('https://localhost/api/node/v1/handshake', [
            'node_backend_protocol' => 'nanmonee-node-v1',
            'node_backend_version' => '0.19.0',
            'kernel_version' => 'v1.14.4',
            'kernel_commit' => 'c005f35300ce76427dc285481ec5695f5b179cd2',
            'report_protocol' => 'nanmonee-traffic-v1',
            'access_protocol' => 'nanmonee-access-v1',
            ...$extra,
        ]);
    }

    private function fetchTask(Node $node): TestResponse
    {
        return $this->withHeaders([
            'Accept' => 'application/json',
            'Authorization' => 'Bearer '.$node->api_key,
            'X-Nanmonee-Node-Id' => (string) $node->id,
            'X-Nanmonee-Unlock-Protocol' => VpsUnlock::PROTOCOL,
        ])->get('https://localhost/api/node/v1/unlock');
    }

    private function submitReport(Node $node, array $overrides = []): TestResponse
    {
        return $this->withHeaders([
            'Authorization' => 'Bearer '.$node->api_key,
            'X-Nanmonee-Node-Id' => (string) $node->id,
        ])->postJson('https://localhost/api/node/v1/unlock', [
            'protocol' => VpsUnlock::PROTOCOL,
            'agent_version' => '0.19.0',
            'sampled_at' => now()->timestamp,
            'egress_ipv4' => '1.1.1.1',
            'egress_ipv6' => null,
            'services' => $this->sampleServices(),
            ...$overrides,
        ]);
    }

    private function sampleServices(): array
    {
        return [
            'google' => ['ipv4' => ['status' => 'restricted', 'region' => 'CN', 'detail' => 'Google 地区归属 CN（送中）'], 'ipv6' => null],
            'youtube' => ['ipv4' => ['status' => 'unlocked', 'region' => 'US', 'detail' => null], 'ipv6' => null],
            'facebook' => ['ipv4' => ['status' => 'unlocked', 'region' => 'US', 'detail' => null], 'ipv6' => null],
            'x' => ['ipv4' => ['status' => 'unlocked', 'region' => null, 'detail' => null], 'ipv6' => null],
            'instagram' => ['ipv4' => ['status' => 'restricted', 'region' => null, 'detail' => 'Instagram 触发限流'], 'ipv6' => null],
            'tiktok' => ['ipv4' => ['status' => 'unlocked', 'region' => 'JP', 'detail' => null], 'ipv6' => null],
            'reddit' => ['ipv4' => ['status' => 'unlocked', 'region' => null, 'detail' => null], 'ipv6' => null],
            'openai' => ['ipv4' => ['status' => 'unlocked', 'region' => 'US', 'detail' => null], 'ipv6' => null],
            'claude' => ['ipv4' => ['status' => 'unlocked', 'region' => 'US', 'detail' => '地区支持（网页需浏览器验证）'], 'ipv6' => null],
            'gemini' => ['ipv4' => ['status' => 'unlocked', 'region' => 'US', 'detail' => null], 'ipv6' => null],
            'netflix' => ['ipv4' => ['status' => 'restricted', 'region' => 'US', 'detail' => '仅自制剧'], 'ipv6' => null],
            'disney_plus' => ['ipv4' => ['status' => 'blocked', 'region' => null, 'detail' => '地区不支持'], 'ipv6' => null],
            'prime_video' => ['ipv4' => ['status' => 'unlocked', 'region' => 'US', 'detail' => null], 'ipv6' => null],
            'spotify' => ['ipv4' => ['status' => 'unlocked', 'region' => 'JP', 'detail' => null], 'ipv6' => null],
        ];
    }
}
