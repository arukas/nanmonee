<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $tag
 * @property string $url
 * @property bool $is_active
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @method static \Illuminate\Database\Eloquent\Builder<static>|OutboundRuleSet newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|OutboundRuleSet newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|OutboundRuleSet query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|OutboundRuleSet whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|OutboundRuleSet whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|OutboundRuleSet whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|OutboundRuleSet whereTag($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|OutboundRuleSet whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|OutboundRuleSet whereUrl($value)
 * @mixin \Eloquent
 */
#[Fillable(['tag', 'url', 'is_active'])]
class OutboundRuleSet extends Model
{
    public const string TAG_PATTERN = '/\A[a-z0-9][a-z0-9_-]{0,63}\z/';

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }
}
