<?php

namespace App\Models;

use App\Enums\ResetMode;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $name
 * @property int|null $quota_gib
 * @property ResetMode $reset_mode
 * @property bool $is_active
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property int|null $five_hour_quota_gib
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\AccessGroup> $accessGroups
 * @property-read int|null $access_groups_count
 * @property-read \Illuminate\Database\Eloquent\Collection<int, \App\Models\MemberAssignment> $assignments
 * @property-read int|null $assignments_count
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan whereFiveHourQuotaGib($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan whereIsActive($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan whereName($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan whereQuotaGib($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan whereResetMode($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Plan whereUpdatedAt($value)
 * @mixin \Eloquent
 */
#[Fillable(['name', 'quota_gib', 'five_hour_quota_gib', 'reset_mode', 'is_active'])]
class Plan extends Model
{
    public function accessGroups(): BelongsToMany
    {
        return $this->belongsToMany(AccessGroup::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(MemberAssignment::class);
    }

    public function quotaBytes(): ?int
    {
        return $this->quota_gib === null ? null : $this->quota_gib * MemberAssignment::BYTES_PER_GIB;
    }

    public function fiveHourQuotaBytes(): ?int
    {
        if ($this->reset_mode !== ResetMode::WeeklyMonday || $this->five_hour_quota_gib === null) {
            return null;
        }

        return $this->five_hour_quota_gib * MemberAssignment::BYTES_PER_GIB;
    }

    protected function casts(): array
    {
        return [
            'quota_gib' => 'integer',
            'five_hour_quota_gib' => 'integer',
            'reset_mode' => ResetMode::class,
            'is_active' => 'boolean',
        ];
    }
}
