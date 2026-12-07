<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $node_id
 * @property int $actor_id
 * @property string $action
 * @property array<array-key, mixed>|null $values_before
 * @property array<array-key, mixed> $values_after
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read \App\Models\User $actor
 * @property-read \App\Models\Node $node
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeOperation newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeOperation newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeOperation query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeOperation whereAction($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeOperation whereActorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeOperation whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeOperation whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeOperation whereNodeId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeOperation whereValuesAfter($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|NodeOperation whereValuesBefore($value)
 * @mixin \Eloquent
 */
#[Fillable(['node_id', 'actor_id', 'action', 'values_before', 'values_after'])]
class NodeOperation extends Model
{
    public const ?string UPDATED_AT = null;

    protected function casts(): array
    {
        return ['values_before' => 'array', 'values_after' => 'array'];
    }

    public function node(): BelongsTo
    {
        return $this->belongsTo(Node::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
