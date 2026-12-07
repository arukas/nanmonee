<?php

namespace Tests\Feature;

use App\Models\ProbeResult;
use App\Models\ProbeTarget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProbeTargetTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_manages_probe_targets_from_one_page(): void
    {
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);

        $this->get(route('probes.index'))->assertOk()->assertSee('探针地址');

        $this->post(route('probes.store'), [
            'name' => '上海电信',
            'type' => 'icmp',
            'target' => '1.1.1.1',
            'interval_seconds' => 60,
            'timeout_ms' => 3000,
            'sort_order' => 0,
            'is_active' => '1',
        ])->assertRedirect(route('probes.index'));

        $target = ProbeTarget::sole();
        $this->assertSame('icmp', $target->type->value);
        $this->assertSame('1.1.1.1', $target->target);
        $this->assertTrue($target->is_active);
    }

    public function test_tcp_target_without_port_uses_the_type_default(): void
    {
        $target = ProbeTarget::create([
            'name' => 'TCP 探测', 'type' => 'tcp', 'target' => 'example.com',
            'interval_seconds' => 60, 'timeout_ms' => 3000, 'sort_order' => 0, 'is_active' => true,
        ]);

        $this->assertSame(['host' => 'example.com', 'port' => 443], $target->endpoint());

        $target->update(['target' => 'example.com:8443']);
        $this->assertSame(['host' => 'example.com', 'port' => 8443], $target->refresh()->endpoint());

        $icmp = ProbeTarget::create([
            'name' => 'ICMP 探测', 'type' => 'icmp', 'target' => '1.1.1.1',
            'interval_seconds' => 60, 'timeout_ms' => 3000, 'sort_order' => 0, 'is_active' => true,
        ]);
        $this->assertSame(['host' => '1.1.1.1', 'port' => null], $icmp->endpoint());
    }

    public function test_icmp_rejects_a_port_suffix(): void
    {
        $this->signIn(User::factory()->admin()->create());

        $this->post(route('probes.store'), [
            'name' => '坏目标', 'type' => 'icmp', 'target' => '1.1.1.1:80',
            'interval_seconds' => 60, 'timeout_ms' => 3000, 'sort_order' => 0, 'is_active' => '1',
        ])->assertStatus(422);

        $this->assertSame(0, ProbeTarget::count());
    }

    public function test_duplicate_type_and_target_is_rejected(): void
    {
        $this->signIn(User::factory()->admin()->create());
        foreach ([1, 2] as $attempt) {
            $this->post(route('probes.store'), [
                'name' => '重复 '.$attempt, 'type' => 'https', 'target' => 'Example.com',
                'interval_seconds' => 60, 'timeout_ms' => 3000, 'sort_order' => 0, 'is_active' => '1',
            ]);
        }

        $this->assertSame(1, ProbeTarget::count());
    }

    public function test_removing_a_target_cascades_its_results(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $target = ProbeTarget::create([
            'name' => '待删', 'type' => 'http', 'target' => 'example.com',
            'interval_seconds' => 60, 'timeout_ms' => 3000, 'sort_order' => 0, 'is_active' => true,
        ]);
        $node = $this->makeNode(['is_active' => true]);
        ProbeResult::create([
            'probe_target_id' => $target->id, 'node_id' => $node->id,
            'latency_ms' => 23, 'sampled_at' => now(),
        ]);

        $this->delete(route('probes.destroy', $target))->assertRedirect(route('probes.index'));

        $this->assertSame(0, ProbeTarget::count());
        $this->assertSame(0, ProbeResult::count());
    }

    public function test_the_vps_page_shows_the_latest_latency_per_node_and_target(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $node = $this->makeNode(['is_active' => true, 'name' => '东京节点']);
        $target = ProbeTarget::create([
            'name' => '上海', 'type' => 'icmp', 'target' => '1.1.1.1',
            'interval_seconds' => 60, 'timeout_ms' => 3000, 'sort_order' => 0, 'is_active' => true,
        ]);
        ProbeResult::create([
            'probe_target_id' => $target->id, 'node_id' => $node->id,
            'latency_ms' => 87, 'sampled_at' => now(),
        ]);

        $this->get(route('vps.show', $node->vps))
            ->assertOk()
            ->assertSee('节点实测延迟')
            ->assertSee('87 ms')
            ->assertSee('东京节点');
    }

    public function test_the_vps_page_says_so_when_no_target_exists(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $node = $this->makeNode(['is_active' => true]);

        $this->get(route('vps.show', $node->vps))
            ->assertOk()
            ->assertSee('还没有探针地址');
    }

    public function test_a_member_cannot_reach_probe_management(): void
    {
        $this->signIn(User::factory()->create(['is_admin' => false]));

        $this->get(route('probes.index'))->assertForbidden();
    }
}
