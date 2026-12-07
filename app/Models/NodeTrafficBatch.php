<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $node_id
 * @property string $batch_id
 * @property string $payload_hash
 * @property int $sampled_from
 * @property int $sampled_to
 * @property \Carbon\CarbonImmutable $received_at
 * @property string $usage_date
 * @property string $business_timezone
 * @property array<array-key, mixed> $entries
 * @property numeric $traffic_multiplier
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeTrafficBatch newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeTrafficBatch newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeTrafficBatch query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeTrafficBatch whereBatchId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeTrafficBatch whereBusinessTimezone($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeTrafficBatch whereEntries($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeTrafficBatch whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeTrafficBatch whereNodeId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeTrafficBatch wherePayloadHash($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeTrafficBatch whereReceivedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeTrafficBatch whereSampledFrom($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeTrafficBatch whereSampledTo($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeTrafficBatch whereTrafficMultiplier($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeTrafficBatch whereUsageDate($value)
 * @mixin \Eloquent
 */
#[Fillable(['node_id', 'batch_id', 'payload_hash', 'sampled_from', 'sampled_to', 'received_at', 'usage_date', 'business_timezone', 'traffic_multiplier', 'entries'])]
class NodeTrafficBatch extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['sampled_from' => 'integer', 'sampled_to' => 'integer', 'received_at' => 'immutable_datetime', 'usage_date' => 'string', 'traffic_multiplier' => 'decimal:2', 'entries' => 'array'];
    }
}
