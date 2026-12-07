<?php

namespace App\Services;

use App\Models\MemberAssignment;
use App\Models\SiteResetSetting;
use App\Models\User;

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
        $usedBytes = ($assignment?->upload_bytes ?? 0) + ($assignment?->download_bytes ?? 0);
        $quota = $assignment?->quotaBytes();
        $remainingBytes = $quota === null ? null : ($usedBytes >= $quota ? 0 : $quota - $usedBytes);
        $now = now();
        [$status, $description, $active] = match (true) {
            ! $member->is_active => ['账号已停用', '账号当前已停用，剩余额度暂不可用，请联系管理员。', false],
            ! $assignment => ['未分配套餐', '尚未分配套餐，请联系管理员配置额度与有效期。', false],
            (bool) $assignment->revoked_at => ['分配已撤销', '当前分配已撤销，历史用量保留，请联系管理员重新分配。', false],
            $assignment->expires_at?->lte($now) => ['分配已到期', '有效期已结束，剩余额度暂不可用，请联系管理员延期。', false],
            $quota !== null && $usedBytes > $quota => ['流量已超额', '当前用量已超过额度，请等待重置或联系管理员调整。', false],
            $quota !== null && $remainingBytes === 0 => ['额度已用尽', '当前没有剩余额度，请等待重置或联系管理员调整。', false],
            default => ['分配有效', '这里展示当前分配及已记录的用量。', true],
        };

        return [
            'assignment' => $assignment,
            'settings' => $settings,
            'used_bytes' => $usedBytes,
            'remaining_bytes' => $remainingBytes,
            'status' => $status,
            'description' => $description,
            'active' => $active,
            'effective_reset_mode' => $assignment ? app(ResetCalendar::class)->mode($assignment, $settings) : null,
            'reset_due' => $assignment?->next_reset_at?->lte($now) ?? false,
        ];
    }
}
