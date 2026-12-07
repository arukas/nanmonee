<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $setting_id
 * @property int $actor_id
 * @property array<array-key, mixed> $values_before
 * @property array<array-key, mixed> $values_after
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read \App\Models\User $actor
 * @property-read \App\Models\SiteResetSetting $setting
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSettingOperation newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSettingOperation newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSettingOperation query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSettingOperation whereActorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSettingOperation whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSettingOperation whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSettingOperation whereSettingId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSettingOperation whereValuesAfter($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|SiteResetSettingOperation whereValuesBefore($value)
 * @mixin \Eloquent
 */
#[Fillable(['setting_id', 'actor_id', 'values_before', 'values_after'])]
class SiteResetSettingOperation extends Model
{
    public const ?string UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'values_before' => 'array',
            'values_after' => 'array',
        ];
    }

    public function setting(): BelongsTo
    {
        return $this->belongsTo(SiteResetSetting::class, 'setting_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
