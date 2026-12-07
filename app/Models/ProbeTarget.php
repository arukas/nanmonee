<?php

namespace App\Models;

use App\Enums\ProbeType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One address the nodes measure latency against.
 *
 * Targets are global: every active node probes every active target, so adding a
 * target is the whole of "probe address management" — there is no per-node
 * assignment to keep in sync.
 *
 * @property int $id
 * @property string $name
 * @property ProbeType $type
 * @property string $target
 * @property int $interval_seconds
 * @property int $timeout_ms
 * @property int $sort_order
 * @property bool $is_active
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\ProbeResult> $results
 * @property-read int|null $results_count
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeTarget active()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeTarget newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeTarget newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeTarget query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeTarget whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeTarget whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeTarget whereIntervalSeconds($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeTarget whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeTarget whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeTarget whereSortOrder($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeTarget whereTarget($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeTarget whereTimeoutMs($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeTarget whereType($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeTarget whereUpdatedAt($value)
 * @mixin \Eloquent
 */
#[Fillable(['name', 'type', 'target', 'interval_seconds', 'timeout_ms', 'sort_order', 'is_active'])]
class ProbeTarget extends Model
{
    /**
     * Bounds the value the node is asked to dial.
     */
    public const string HOST_PATTERN = '/\A(?=.{1,253}\z)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\z/i';

    public function results(): HasMany
    {
        return $this->hasMany(ProbeResult::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * The host and optional port carried by `target`, split for the probe.
     *
     * @return array{host: string, port: int|null}
     */
    public function endpoint(): array
    {
        if (str_contains($this->target, ':')) {
            [$host, $port] = explode(':', $this->target, 2);

            return ['host' => $host, 'port' => (int) $port];
        }

        return ['host' => $this->target, 'port' => $this->type->defaultPort()];
    }

    protected function casts(): array
    {
        return [
            'type' => ProbeType::class,
            'interval_seconds' => 'integer',
            'timeout_ms' => 'integer',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
