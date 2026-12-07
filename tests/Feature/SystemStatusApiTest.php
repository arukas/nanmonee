<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Models\NodeSystemStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SystemStatusApiTest extends TestCase
{
    use RefreshDatabase;

    private Node $node;

    protected function setUp(): void
    {
        parent::setUp();
        $this->node = $this->makeNode(['is_active' => true]);
    }

    public function test_a_node_stores_its_system_report(): void
    {
        $this->report()->assertOk()->assertJson(['accepted' => true]);

        $status = NodeSystemStatus::sole();
        $this->assertSame($this->node->id, $status->node_id);
        $this->assertSame('nanmonee-sysinfo-v1', $status->report_protocol);
        $this->assertSame('0.11.0', $status->agent_version);
        $this->assertSame('Debian GNU/Linux 13 (trixie)', $status->os);
        $this->assertSame(4, $status->cpu_cores);
        $this->assertSame('Intel(R) Xeon(R) CPU E5-2680 v4 @ 2.40GHz', $status->cpu_model);
        $this->assertSame(12.5, $status->cpu_percent);
        $this->assertSame(2048, $status->memory_used_bytes);
        $this->assertSame(50.0, $status->memoryPercent());
        $this->assertCount(2, $status->disks);
        $this->assertSame('/', $status->primaryDisk()['mount']);
        $this->assertSame(75.0, $status->primaryDisk()['percent']);
    }

    public function test_only_the_newest_sample_is_kept(): void
    {
        $this->report(['sampled_at' => now()->subMinute()->timestamp])->assertOk();
        $this->report(['sampled_at' => now()->timestamp, 'usage' => [
            'cpu_percent' => 44.0,
            'load' => ['one' => 0.1, 'five' => 0.2, 'fifteen' => 0.3],
            'memory' => ['total_bytes' => 4096, 'used_bytes' => 1024, 'available_bytes' => 3072],
            'swap' => ['total_bytes' => 0, 'used_bytes' => 0, 'available_bytes' => 0],
            'disk' => [],
            'disk_error' => 'no real filesystem is mounted',
            'process' => ['rss_bytes' => 1024, 'threads' => 8, 'goroutines' => 12],
        ]])->assertOk();

        $this->assertSame(1, NodeSystemStatus::count());
        $this->assertSame(44.0, NodeSystemStatus::sole()->cpu_percent);
    }

    public function test_a_delayed_report_does_not_replace_a_newer_sample(): void
    {
        $this->report(['sampled_at' => now()->timestamp, 'usage' => $this->usage(['cpu_percent' => 30.0])])->assertOk();
        $this->report(['sampled_at' => now()->subMinutes(5)->timestamp, 'usage' => $this->usage(['cpu_percent' => 90.0])])
            ->assertOk()->assertJson(['accepted' => false, 'reason' => 'stale_sample']);

        $this->assertSame(30.0, NodeSystemStatus::sole()->cpu_percent);
    }

    public function test_each_node_keeps_its_own_row(): void
    {
        $other = $this->makeNode(['is_active' => true], $this->node->vps);

        $this->report()->assertOk();
        $this->report([], $other)->assertOk();

        $this->assertSame(2, NodeSystemStatus::count());
    }

    public function test_the_protocol_and_shapes_are_enforced(): void
    {
        $this->report(['protocol' => 'nanmonee-sysinfo-v2'])->assertStatus(422);
        $this->report(['agent_version' => 'not-a-version'])->assertStatus(422);
        $this->report(['usage' => ['cpu_percent' => 101]])->assertStatus(422);
        $this->report(['system' => ['cpu' => ['cores' => -1]]])->assertStatus(422);
        $this->report(['sampled_at' => 0])->assertStatus(422);
        $this->report(['usage' => ['disk' => array_fill(0, 9, $this->disk())]])->assertStatus(422);

        $this->assertSame(0, NodeSystemStatus::count());
    }

    public function test_system_reports_require_node_authentication(): void
    {
        $this->postJson('https://localhost/api/node/v1/system', $this->payload())->assertUnauthorized();
    }

    public function test_an_inactive_node_cannot_report(): void
    {
        $this->node->forceFill(['is_active' => false])->save();

        $this->report()->assertForbidden();
    }

    public function test_the_response_is_not_cacheable(): void
    {
        $response = $this->report()->assertOk();

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    private function disk(): array
    {
        return ['mount' => '/', 'total_bytes' => 100, 'used_bytes' => 80, 'available_bytes' => 20];
    }

    private function usage(array $overrides = []): array
    {
        return [
            'cpu_percent' => 12.5,
            'load' => ['one' => 0.5, 'five' => 0.6, 'fifteen' => 0.7],
            'memory' => ['total_bytes' => 4096, 'used_bytes' => 2048, 'available_bytes' => 2048],
            'swap' => ['total_bytes' => 0, 'used_bytes' => 0, 'available_bytes' => 0],
            'disk' => [
                ['mount' => '/', 'total_bytes' => 100, 'used_bytes' => 75, 'available_bytes' => 25],
                ['mount' => '/var', 'total_bytes' => 200, 'used_bytes' => 20, 'available_bytes' => 180],
            ],
            'disk_error' => null,
            'process' => ['rss_bytes' => 4096, 'threads' => 10, 'goroutines' => 20],
            ...$overrides,
        ];
    }

    private function payload(array $overrides = []): array
    {
        return [
            'protocol' => 'nanmonee-sysinfo-v1',
            'agent_version' => '0.11.0',
            'kernel_version' => 'v1.14.4',
            'kernel_commit' => 'c005f353',
            'sampled_at' => now()->timestamp,
            'uptime_seconds' => 3600,
            'system' => [
                'hostname' => 'node-host-1',
                'os' => 'Debian GNU/Linux 13 (trixie)',
                'kernel' => '6.1.0-30-amd64',
                'arch' => 'x86_64',
                'virtualization' => 'kvm',
                'boot_time' => now()->subHour()->timestamp,
                'cpu' => [
                    'model' => 'Intel(R) Xeon(R) CPU E5-2680 v4 @ 2.40GHz',
                    'cores' => 4,
                    'physical_cores' => 2,
                    'mhz' => 2400,
                ],
                'memory_total_bytes' => 4096,
                'swap_total_bytes' => 0,
            ],
            'usage' => $this->usage(),
            ...$overrides,
        ];
    }

    private function report(array $overrides = [], ?Node $node = null)
    {
        $node ??= $this->node;

        return $this->postJson('https://localhost/api/node/v1/system', $this->payload($overrides), [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer '.$node->api_key,
            'X-Nanmonee-Node-Id' => (string) $node->id,
        ]);
    }
}
