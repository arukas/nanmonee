<?php

namespace App\Services;

use App\Enums\ResetMode;
use App\Models\MemberAssignment;
use App\Models\SiteResetSetting;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Shared read-only view of a member's quota, usage and entitlement state.
 *
 * The web usage page and the Telegram reports must not drift apart, so both
 * consume this summary instead of recomputing status independently.
 */
class MemberUsageService
{
    /**
     * @return array{
     *     assignment: MemberAssignment|null,
     *     settings: SiteResetSetting,
     *     used_bytes: int,
     *     remaining_bytes: int|null,
     *     weekly: bool,
     *     five_hour: array{quota: int, used: int, remaining: int, resets_at: CarbonImmutable|null}|null,
     *     upload_bytes: int,
     *     download_bytes: int,
     *     weekly_reset_at: CarbonImmutable|null,
     *     status: string,
     *     description: string,
     *     active: bool,
     *     effective_reset_mode: \App\Enums\ResetMode|null,
     *     reset_due: bool
     * }
     */
    public function summary(User $member): array
    {
        $assignment = $member->assignment?->load('plan.accessGroups');
        $settings = SiteResetSetting::findOrFail(1);
        $now = CarbonImmutable::now();
        $calendar = app(ResetCalendar::class);
        $mode = $assignment ? $calendar->mode($assignment, $settings) : null;
        $weekly = $mode === ResetMode::WeeklyMonday;
        $rolledOver = $weekly && $assignment->weeklyResetDue($now);
        $weeklyReset = $weekly ? $assignment->next_reset_at : null;
        if ($weekly && ($rolledOver || ! $weeklyReset)) {
            $weeklyReset = $calendar->next($assignment, $settings, $now);
        }
        $upload = $rolledOver ? 0 : ($assignment?->upload_bytes ?? 0);
        $download = $rolledOver ? 0 : ($assignment?->download_bytes ?? 0);
        $usedBytes = $upload + $download;
        $quota = $assignment?->quotaBytes();
        $remainingBytes = $quota === null ? null : ($usedBytes >= $quota ? 0 : $quota - $usedBytes);
        $fiveHour = null;
        $windowQuota = $weekly ? $assignment->plan->fiveHourQuotaBytes() : null;
        if ($windowQuota !== null) {
            $used = $assignment->fiveHourUsedBytes($now);
            $fiveHour = [
                'quota' => $windowQuota,
                'used' => $used,
                'remaining' => max(0, $windowQuota - $used),
                'resets_at' => $assignment->fiveHourResetsAt($now),
            ];
        }

        $weekFull = $weekly && $remainingBytes === 0;
        $windowFull = $fiveHour !== null && $fiveHour['remaining'] === 0;
        $recovery = $weekFull ? $weeklyReset : null;
        if ($windowFull && $fiveHour['resets_at']) {
            $recovery = $recovery ? $recovery->max($fiveHour['resets_at']) : $fiveHour['resets_at'];
        }
        $recoveryLabel = $recovery?->gt($now)
            ? '预计恢复：'.$recovery->setTimezone($settings->business_timezone)->format('Y-m-d H:i:s').'（'.$settings->business_timezone.'）'
            : '请等待重置或联系管理员调整套餐。';
        [$status, $description, $active] = match (true) {
            ! $member->is_active => ['账号已停用', '账号当前已停用，剩余额度暂不可用，请联系管理员。', false],
            ! $assignment => ['未分配套餐', '尚未分配套餐，请联系管理员配置额度与有效期。', false],
            (bool) $assignment->revoked_at => ['分配已撤销', '当前分配已撤销，历史用量保留，请联系管理员重新分配。', false],
            $assignment->expires_at?->lte($now) => ['分配已到期', '有效期已结束，剩余额度暂不可用，请联系管理员延期。', false],
            $weekFull && $windowFull => ['本周和 5 小时额度均已用尽', $recoveryLabel, false],
            $weekFull => ['本周额度已用尽', $recoveryLabel, false],
            $windowFull => ['5 小时额度已用尽', $recoveryLabel, false],
            $quota !== null && $usedBytes > $quota => ['流量已超额', '当前用量已超过额度，请等待重置或联系管理员调整。', false],
            $quota !== null && $remainingBytes === 0 => ['额度已用尽', '当前没有剩余额度，请等待重置或联系管理员调整。', false],
            default => ['分配有效', '这里展示当前分配及已记录的用量。', true],
        };

        return [
            'assignment' => $assignment,
            'settings' => $settings,
            'used_bytes' => $usedBytes,
            'remaining_bytes' => $remainingBytes,
            'weekly' => $weekly,
            'five_hour' => $fiveHour,
            'upload_bytes' => $upload,
            'download_bytes' => $download,
            'weekly_reset_at' => $weeklyReset,
            'status' => $status,
            'description' => $description,
            'active' => $active,
            'effective_reset_mode' => $mode,
            'reset_due' => $assignment?->next_reset_at?->lte($now) ?? false,
        ];
    }
}
