<?php

namespace App\NodeApi;

use App\Models\Node;
use App\Models\NodeSystemStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Stores the newest system report from a node.
 *
 * The agent samples every push tick, but nothing is accumulated here: one row
 * per node is upserted in place, so the table stays small no matter how long a
 * host runs. That makes the endpoint cheap enough to call every minute.
 */
class SystemStatusController
{
    public function __invoke(Request $request): JsonResponse
    {
        /** @var Node $node */
        $node = $request->attributes->get('authenticated_node');

        $payload = $request->validate([
            'protocol' => ['required', 'string', 'in:'.NodeSystemStatus::REPORT_PROTOCOL],
            'agent_version' => ['required', 'string', 'max:32', 'regex:/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?$/'],
            'kernel_version' => ['nullable', 'string', 'max:32'],
            'kernel_commit' => ['nullable', 'string', 'max:40', 'regex:/^[0-9a-f]*$/'],
            'sampled_at' => ['required', 'integer', 'min:1'],
            'uptime_seconds' => ['required', 'integer', 'min:0', 'max:100000000'],

            'system' => ['required', 'array'],
            'system.hostname' => ['nullable', 'string', 'max:253'],
            'system.os' => ['nullable', 'string', 'max:128'],
            'system.kernel' => ['nullable', 'string', 'max:64'],
            'system.arch' => ['nullable', 'string', 'max:32'],
            'system.virtualization' => ['nullable', 'string', 'max:32'],
            'system.boot_time' => ['required', 'integer', 'min:0'],
            'system.cpu' => ['required', 'array'],
            'system.cpu.model' => ['nullable', 'string', 'max:128'],
            'system.cpu.cores' => ['required', 'integer', 'min:0', 'max:4096'],
            'system.cpu.physical_cores' => ['required', 'integer', 'min:0', 'max:4096'],
            'system.cpu.mhz' => ['required', 'integer', 'min:0', 'max:100000'],
            'system.memory_total_bytes' => ['required', 'integer', 'min:0'],
            'system.swap_total_bytes' => ['required', 'integer', 'min:0'],

            'usage' => ['required', 'array'],
            'usage.cpu_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'usage.load' => ['required', 'array'],
            'usage.load.one' => ['required', 'numeric', 'min:0', 'max:100000'],
            'usage.load.five' => ['required', 'numeric', 'min:0', 'max:100000'],
            'usage.load.fifteen' => ['required', 'numeric', 'min:0', 'max:100000'],
            'usage.memory' => ['required', 'array'],
            'usage.memory.total_bytes' => ['required', 'integer', 'min:0'],
            'usage.memory.used_bytes' => ['required', 'integer', 'min:0'],
            'usage.memory.available_bytes' => ['required', 'integer', 'min:0'],
            'usage.swap' => ['required', 'array'],
            'usage.swap.total_bytes' => ['required', 'integer', 'min:0'],
            'usage.swap.used_bytes' => ['required', 'integer', 'min:0'],
            'usage.swap.available_bytes' => ['required', 'integer', 'min:0'],
            'usage.disk' => ['present', 'array', 'max:'.NodeSystemStatus::MAX_DISKS],
            'usage.disk.*.mount' => ['required', 'string', 'max:255'],
            'usage.disk.*.total_bytes' => ['required', 'integer', 'min:0'],
            'usage.disk.*.used_bytes' => ['required', 'integer', 'min:0'],
            'usage.disk.*.available_bytes' => ['required', 'integer', 'min:0'],
            'usage.disk_error' => ['nullable', 'string', 'max:120'],
            'usage.process' => ['required', 'array'],
            'usage.process.rss_bytes' => ['required', 'integer', 'min:0'],
            'usage.process.threads' => ['required', 'integer', 'min:0', 'max:65535'],
            'usage.process.goroutines' => ['required', 'integer', 'min:0', 'max:65535'],
        ]);

        $reportedAt = now();
        $sampledAt = now()->setTimestamp($payload['sampled_at']);

        // A retried or delayed report must not replace a newer reading.
        $stored = NodeSystemStatus::where('node_id', $node->id)->first();
        if ($stored !== null && $stored->sampled_at->greaterThan($sampledAt)) {
            return response()
                ->json(['accepted' => false, 'reason' => 'stale_sample'])
                ->header('Cache-Control', 'no-store, private');
        }

        $memory = $payload['usage']['memory'];
        $swap = $payload['usage']['swap'];

        NodeSystemStatus::updateOrCreate(
            ['node_id' => $node->id],
            [
                'report_protocol' => $payload['protocol'],
                'agent_version' => $payload['agent_version'],
                'kernel_version' => $payload['kernel_version'] ?? null,
                'kernel_commit' => $payload['kernel_commit'] ?? null,
                'hostname' => $payload['system']['hostname'] ?? null,
                'os' => $payload['system']['os'] ?? null,
                'kernel' => $payload['system']['kernel'] ?? null,
                'arch' => $payload['system']['arch'] ?? null,
                'virtualization' => $payload['system']['virtualization'] ?? null,
                'cpu_model' => $payload['system']['cpu']['model'] ?? null,
                'cpu_cores' => $payload['system']['cpu']['cores'],
                'cpu_physical_cores' => $payload['system']['cpu']['physical_cores'],
                'cpu_mhz' => $payload['system']['cpu']['mhz'],
                'memory_total_bytes' => $payload['system']['memory_total_bytes'],
                'swap_total_bytes' => $payload['system']['swap_total_bytes'],
                'boot_time' => $payload['system']['boot_time'],
                'uptime_seconds' => $payload['uptime_seconds'],
                'cpu_percent' => $payload['usage']['cpu_percent'],
                'load_one' => $payload['usage']['load']['one'],
                'load_five' => $payload['usage']['load']['five'],
                'load_fifteen' => $payload['usage']['load']['fifteen'],
                'memory_used_bytes' => $memory['used_bytes'],
                'memory_available_bytes' => $memory['available_bytes'],
                'swap_used_bytes' => $swap['used_bytes'],
                'disks' => array_map(static fn (array $disk): array => [
                    'mount' => $disk['mount'],
                    'total_bytes' => $disk['total_bytes'],
                    'used_bytes' => $disk['used_bytes'],
                    'available_bytes' => $disk['available_bytes'],
                ], $payload['usage']['disk']),
                'disk_error' => $payload['usage']['disk_error'] ?? null,
                'process_rss_bytes' => $payload['usage']['process']['rss_bytes'],
                'process_threads' => $payload['usage']['process']['threads'],
                'process_goroutines' => $payload['usage']['process']['goroutines'],
                'sampled_at' => $sampledAt,
                'reported_at' => $reportedAt,
            ],
        );

        return response()
            ->json(['accepted' => true, 'sampled_at' => $payload['sampled_at']])
            ->header('Cache-Control', 'no-store, private');
    }
}
