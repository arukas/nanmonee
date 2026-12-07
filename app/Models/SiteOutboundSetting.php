<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property array<array-key, mixed> $outbound_rules
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteOutboundSetting newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteOutboundSetting newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteOutboundSetting query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteOutboundSetting whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteOutboundSetting whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteOutboundSetting whereOutboundRules($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteOutboundSetting whereUpdatedAt($value)
 * @mixin \Eloquent
 */
class SiteOutboundSetting extends Model
{
    protected function casts(): array
    {
        return ['outbound_rules' => 'array'];
    }
}
