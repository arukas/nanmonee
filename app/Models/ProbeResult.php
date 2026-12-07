<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The latest measurement a single node produced for one target.
 *
 * One row per (target, node): the panel keeps the newest sample only, so a page
 * render never aggregates history it does not have.
 *
 * @property int $id
 * @property int $probe_target_id
 * @property int $node_id
 * @property int|null $latency_ms
 * @property string|null $error
 * @property \Illuminate\Support\Carbon $sampled_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Node $node
 * @property-read \App\Models\ProbeTarget $target
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeResult newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeResult newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeResult query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeResult whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeResult whereError($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeResult whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeResult whereLatencyMs($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeResult whereNodeId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeResult whereProbeTargetId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeResult whereSampledAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|ProbeResult whereUpdatedAt($value)
 * @mixin \Eloquent
 */
#[Fillable(['probe_target_id', 'node_id', 'latency_ms', 'error', 'sampled_at'])]
class ProbeResult extends Model
{
    public function target(): BelongsTo
    {
        return $this->belongsTo(ProbeTarget::class, 'probe_target_id');
    }

    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    protected function casts(): array
    {
        return [
            'latency_ms' => 'integer',
            'sampled_at' => 'datetime',
        ];
    }
}
