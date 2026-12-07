<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Models\ProbeResult;
use App\Models\ProbeTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProbeApiTest extends TestCase
{
    use RefreshDatabase;

    private Node $node;

    protected function setUp(): void
    {
        parent::setUp();
        $this->node = $this->makeNode(['is_active' => true]);
    }

    public function test_a_node_pulls_only_active_targets_with_a_resolved_endpoint(): void
    {
        $icmp = $this->target(['name' => '上海', 'type' => 'icmp', 'target' => '1.1.1.1', 'sort_order' => 1]);
        $tcp = $this->target(['name' => '广州', 'type' => 'tcp', 'target' => 'example.com:8443', 'sort_order' => 2]);
        $this->target(['name' => '停用', 'type' => 'http', 'target' => 'example.org', 'is_active' => false]);

        $response = $this->pull()->assertOk();
        $targets = $response->json('targets');

        $this->assertCount(2, $targets);
        $this->assertSame($icmp->id, $targets[0]['id']);
        $this->assertSame('icmp', $targets[0]['type']);
        $this->assertSame('1.1.1.1', $targets[0]['host']);
        $this->assertNull($targets[0]['port']);
        $this->assertSame('example.com', $targets[1]['host']);
        $this->assertSame(8443, $targets[1]['port']);
        $this->assertSame($tcp->id, $targets[1]['id']);
    }

    public function test_pulling_targets_marks_the_node_seen(): void
    {
        $this->node->forceFill(['last_seen_at' => null])->save();
        $this->pull()->assertOk();

        $this->assertNotNull($this->node->refresh()->last_seen_at);
    }

    public function test_a_node_reports_latency_and_the_latest_sample_wins(): void
    {
        $target = $this->target(['type' => 'icmp', 'target' => '1.1.1.1']);

        $this->report([[
            'target_id' => $target->id, 'latency_ms' => 42, 'error' => null, 'sampled_at' => now()->subMinute()->timestamp,
        ]])->assertOk()->assertJson(['accepted' => 1]);

        $this->assertSame(42, ProbeResult::sole()->latency_ms);

        // A newer sample replaces the stored one.
        $this->report([[
            'target_id' => $target->id, 'latency_ms' => 18, 'error' => null, 'sampled_at' => now()->timestamp,
        ]])->assertOk();

        $this->assertSame(18, ProbeResult::sole()->latency_ms);

        // An older, delayed sample must not overwrite the fresher value.
        $this->report([[
            'target_id' => $target->id, 'latency_ms' => 300, 'error' => null, 'sampled_at' => now()->subMinutes(5)->timestamp,
        ]])->assertOk();

        $this->assertSame(18, ProbeResult::sole()->latency_ms);
    }

    public function test_a_failed_probe_stores_the_error_instead_of_a_latency(): void
    {
        $target = $this->target(['type' => 'tcp', 'target' => 'example.com']);

        $this->report([[
            'target_id' => $target->id, 'latency_ms' => null, 'error' => 'i/o timeout', 'sampled_at' => now()->timestamp,
        ]])->assertOk();

        $result = ProbeResult::sole();
        $this->assertNull($result->latency_ms);
        $this->assertSame('i/o timeout', $result->error);
    }

    public function test_unknown_or_inactive_targets_are_ignored(): void
    {
        $inactive = $this->target(['type' => 'http', 'target' => 'example.org', 'is_active' => false]);

        $this->report([
            ['target_id' => 999, 'latency_ms' => 10, 'error' => null, 'sampled_at' => now()->timestamp],
            ['target_id' => $inactive->id, 'latency_ms' => 11, 'error' => null, 'sampled_at' => now()->timestamp],
        ])->assertOk()->assertJson(['accepted' => 0]);

        $this->assertSame(0, ProbeResult::count());
    }

    public function test_a_sample_with_both_latency_and_error_is_rejected(): void
    {
        $target = $this->target(['type' => 'icmp', 'target' => '1.1.1.1']);

        $this->report([[
            'target_id' => $target->id, 'latency_ms' => 12, 'error' => 'weird', 'sampled_at' => now()->timestamp,
        ]])->assertOk()->assertJson(['accepted' => 0]);

        $this->assertSame(0, ProbeResult::count());
    }

    public function test_probe_endpoints_require_node_authentication(): void
    {
        $this->getJson('https://localhost/api/node/v1/probes')->assertUnauthorized();
        $this->postJson('https://localhost/api/node/v1/probes', ['results' => []])->assertUnauthorized();
    }

    private function target(array $attributes = []): ProbeTarget
    {
        return ProbeTarget::create([
            'name' => '探针', 'type' => 'icmp', 'target' => '1.1.1.1',
            'interval_seconds' => 60, 'timeout_ms' => 3000, 'sort_order' => 0, 'is_active' => true,
            ...$attributes,
        ]);
    }

    private function pull()
    {
        return $this->get('https://localhost/api/node/v1/probes', [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer '.$this->node->api_key,
            'X-Nanmonee-Node-Id' => (string) $this->node->id,
        ]);
    }

    private function report(array $results)
    {
        return $this->postJson('https://localhost/api/node/v1/probes', ['results' => $results], [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer '.$this->node->api_key,
            'X-Nanmonee-Node-Id' => (string) $this->node->id,
        ]);
    }
}
