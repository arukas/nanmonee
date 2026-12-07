<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $setting_id
 * @property int $actor_id
 * @property string $action
 * @property array<array-key, mixed>|null $values_before
 * @property array<array-key, mixed> $values_after
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read \App\Models\User $actor
 * @property-read \App\Models\TelegramSetting $setting
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSettingOperation newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSettingOperation newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSettingOperation query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSettingOperation whereAction($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSettingOperation whereActorId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSettingOperation whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSettingOperation whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSettingOperation whereSettingId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSettingOperation whereValuesAfter($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|TelegramSettingOperation whereValuesBefore($value)
 * @mixin \Eloquent
 */
#[Fillable(['setting_id', 'actor_id', 'action', 'values_before', 'values_after', 'created_at'])]
class TelegramSettingOperation extends Model
{
    public const ?string UPDATED_AT = null;

    public function setting(): BelongsTo
    {
        return $this->belongsTo(TelegramSetting::class, 'setting_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    protected function casts(): array
    {
        return ['values_before' => 'array', 'values_after' => 'array', 'created_at' => 'datetime'];
    }
}
