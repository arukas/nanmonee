<?php

namespace App\Models;

use App\Enums\ResetMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property int $plan_id
 * @property int $upload_bytes
 * @property int $download_bytes
 * @property CarbonImmutable $assigned_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $revoked_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property CarbonImmutable|null $next_reset_at
 * @property CarbonImmutable|null $last_reset_period
 * @property CarbonImmutable|null $five_hour_started_at
 * @property int $five_hour_used_bytes
 * @property-read \App\Models\User $member
 * @property-read \App\Models\Plan $plan
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignment newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignment newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignment query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignment whereAssignedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignment whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignment whereDownloadBytes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignment whereExpiresAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignment whereFiveHourStartedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignment whereFiveHourUsedBytes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignment whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignment whereLastResetPeriod($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignment whereNextResetAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignment wherePlanId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignment whereRevokedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignment whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignment whereUploadBytes($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|MemberAssignment whereUserId($value)
 * @mixin \Eloquent
 */
#[Fillable(['user_id', 'plan_id', 'assigned_at', 'expires_at', 'revoked_at'])]
class MemberAssignment extends Model
{
    public const int BYTES_PER_GIB = 1073741824;

    public const int WINDOW_HOURS = 5;

    public function weeklyResetDue(CarbonImmutable $at): bool
    {
        return ! $this->revoked_at && $this->resetMode() === ResetMode::WeeklyMonday
            && $this->next_reset_at && $this->next_reset_at->lte($at);
    }

    public function fiveHourResetsAt(CarbonImmutable $at): ?CarbonImmutable
    {
        if (! $this->five_hour_started_at || $this->plan->fiveHourQuotaBytes() === null) {
            return null;
        }
        $end = $this->five_hour_started_at->utc()->addHours(self::WINDOW_HOURS);

        return $end->gt($at) ? $end : null;
    }

    public function fiveHourUsedBytes(CarbonImmutable $at): int
    {
        return $this->fiveHourResetsAt($at) ? $this->five_hour_used_bytes : 0;
    }

    protected function casts(): array
    {
        return [
            'upload_bytes' => 'integer',
            'download_bytes' => 'integer',
            'five_hour_started_at' => 'immutable_datetime',
            'five_hour_used_bytes' => 'integer',
            'assigned_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'revoked_at' => 'immutable_datetime',
            'next_reset_at' => 'immutable_datetime',
            'last_reset_period' => 'immutable_date',
        ];
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function planName(): string
    {
        return $this->plan->name;
    }

    public function quotaBytes(): ?int
    {
        return $this->plan->quotaBytes();
    }

    public function resetMode(): ResetMode
    {
        return $this->plan->reset_mode;
    }
}
