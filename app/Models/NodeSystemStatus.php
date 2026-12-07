<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The newest system report from one node.
 *
 * One row per node keeps the table bounded: sampling exists so an operator can
 * see the current CPU, memory and disk load of the host, not to build a metrics
 * archive. A delayed report may not overwrite a newer one, so `sampled_at` and
 * `reported_at` are both kept.
 *
 * @property int $id
 * @property int $node_id
 * @property string $report_protocol
 * @property string $agent_version
 * @property string|null $kernel_version
 * @property string|null $kernel_commit
 * @property string|null $hostname
 * @property string|null $os
 * @property string|null $kernel
 * @property string|null $arch
 * @property string|null $virtualization
 * @property string|null $cpu_model
 * @property int $cpu_cores
 * @property int $cpu_physical_cores
 * @property int $cpu_mhz
 * @property int $memory_total_bytes
 * @property int $swap_total_bytes
 * @property int $boot_time
 * @property int $uptime_seconds
 * @property float $cpu_percent
 * @property float $load_one
 * @property float $load_five
 * @property float $load_fifteen
 * @property int $memory_used_bytes
 * @property int $memory_available_bytes
 * @property int $swap_used_bytes
 * @property array<array-key, mixed>|null $disks
 * @property string|null $disk_error
 * @property int $process_rss_bytes
 * @property int $process_threads
 * @property int $process_goroutines
 * @property \Illuminate\Support\Carbon $sampled_at
 * @property \Illuminate\Support\Carbon $reported_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Node $node
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereAgentVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereArch($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereBootTime($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereCpuCores($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereCpuMhz($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereCpuModel($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereCpuPercent($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereCpuPhysicalCores($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereDiskError($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereDisks($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereHostname($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereKernel($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereKernelCommit($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereKernelVersion($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereLoadFifteen($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereLoadFive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereLoadOne($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereMemoryAvailableBytes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereMemoryTotalBytes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereMemoryUsedBytes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereNodeId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereOs($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereProcessGoroutines($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereProcessRssBytes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereProcessThreads($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereReportProtocol($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereReportedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereSampledAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereSwapTotalBytes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereSwapUsedBytes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereUptimeSeconds($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeSystemStatus whereVirtualization($value)
 * @mixin \Eloquent
 */
class NodeSystemStatus extends Model
{
    public const string REPORT_PROTOCOL = 'nanmonee-sysinfo-v1';

    /** More mounts than this are dropped rather than stored unbounded. */
    public const int MAX_DISKS = 8;

    protected $guarded = [];

    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    /**
     * Uptime in the coarsest useful unit: an operator reads "3 天" not a second
     * count, and a zero uptime means the reading failed rather than a 0s host.
     */
    public function uptimeLabel(): string
    {
        if ($this->uptime_seconds <= 0) {
            return '未知';
        }
        $days = intdiv($this->uptime_seconds, 86400);
        $hours = intdiv($this->uptime_seconds % 86400, 3600);
        if ($days > 0) {
            return $days.' 天 '.$hours.' 小时';
        }
        $minutes = intdiv($this->uptime_seconds % 3600, 60);

        return $hours > 0 ? $hours.' 小时 '.$minutes.' 分钟' : $minutes.' 分钟';
    }

    public function memoryPercent(): float
    {
        if ($this->memory_total_bytes <= 0) {
            return 0.0;
        }

        return round($this->memory_used_bytes * 100 / $this->memory_total_bytes, 2);
    }

    /**
     * The fullest real filesystem, or null when the agent could not read one.
     *
     * @return array{mount: string, total_bytes: int, used_bytes: int, available_bytes: int, percent: float}|null
     */
    public function primaryDisk(): ?array
    {
        $best = null;
        foreach ((array) $this->disks as $disk) {
            if (! is_array($disk) || ! is_string($disk['mount'] ?? null) || ($disk['total_bytes'] ?? 0) <= 0) {
                continue;
            }
            $percent = round(($disk['used_bytes'] ?? 0) * 100 / $disk['total_bytes'], 2);
            if ($best === null || $percent > $best['percent']) {
                $best = [
                    'mount' => $disk['mount'],
                    'total_bytes' => (int) $disk['total_bytes'],
                    'used_bytes' => (int) ($disk['used_bytes'] ?? 0),
                    'available_bytes' => (int) ($disk['available_bytes'] ?? 0),
                    'percent' => $percent,
                ];
            }
        }

        return $best;
    }

    protected function casts(): array
    {
        return [
            'disks' => 'array',
            'cpu_cores' => 'integer',
            'cpu_physical_cores' => 'integer',
            'cpu_mhz' => 'integer',
            'memory_total_bytes' => 'integer',
            'swap_total_bytes' => 'integer',
            'boot_time' => 'integer',
            'uptime_seconds' => 'integer',
            'memory_used_bytes' => 'integer',
            'memory_available_bytes' => 'integer',
            'swap_used_bytes' => 'integer',
            'process_rss_bytes' => 'integer',
            'process_threads' => 'integer',
            'process_goroutines' => 'integer',
            'cpu_percent' => 'float',
            'load_one' => 'float',
            'load_five' => 'float',
            'load_fifteen' => 'float',
            'sampled_at' => 'datetime',
            'reported_at' => 'datetime',
        ];
    }
}
