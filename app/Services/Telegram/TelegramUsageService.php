<?php

namespace App\Services\Telegram;

use App\Models\MemberAssignment;
use App\Models\MemberAssignmentOperation;
use App\Models\SiteResetSetting;
use App\Models\TelegramBinding;
use App\Models\User;
use App\Services\MemberUsageService;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Builds the plain-text daily and on-demand usage messages from the same
 * ledger and entitlement summary that the web usage page uses.
 */
class TelegramUsageService
{
    public function __construct(private readonly MemberUsageService $summaries)
    {
    }

    public function dailyText(TelegramBinding $binding, CarbonImmutable $reportDate, SiteResetSetting $settings): string
    {
        $member = $binding->user;
        $summary = $this->summaries->summary($member);
        $usage = $this->dayUsage($member->id, $reportDate);
        $timezone = $settings->business_timezone;

        $lines = [
            'nanmonee 每日用量',
            '业务日期：'.$reportDate->toDateString().'（'.$timezone.'）',
            '',
            '昨日上传：'.$this->gib($usage['upload']).' GiB',
            '昨日下载：'.$this->gib($usage['download']).' GiB',
            '昨日合计：'.$this->gib($usage['total']).' GiB',
            '',
            ...$this->periodLines($summary, $timezone),
            ...$this->statusLines($summary, $timezone),
            '余额统计时间：'.now($timezone)->format('Y-m-d H:i').'（'.$timezone.'）',
            '',
            '仅统计面板已入账流量。查看详情：'.$this->usageUrl(),
        ];

        return implode("\n", $lines);
    }

    public function usageText(User $member): string
    {
        $summary = $this->summaries->summary($member);
        $timezone = $summary['settings']->business_timezone;
        $today = CarbonImmutable::today($timezone);
        $usage = $this->dayUsage($member->id, $today);
        $assignment = $summary['assignment'];

        return implode("\n", [
            'nanmonee 用量查询',
            '统计时间：'.now($timezone)->format('Y-m-d H:i').'（'.$timezone.'）',
            '',
            '今日已用：'.$this->gib($usage['total']).' GiB（'.$today->toDateString().'）',
            '今日上传：'.$this->gib($usage['upload']).' GiB',
            '今日下载：'.$this->gib($usage['download']).' GiB',
            '',
            '套餐：'.($assignment?->planName() ?? '未分配套餐'),
            '有效期至：'.($assignment?->expires_at?->setTimezone($timezone)->format('Y-m-d H:i') ?? ($assignment ? '长期有效' : '—')),
            ...$this->periodLines($summary, $timezone),
            ...$this->statusLines($summary, $timezone),
            '',
            '仅统计面板已入账流量。查看详情：'.$this->usageUrl(),
        ]);
    }

    /** @return array{key: string, text: string}|null */
    public function quotaAlert(User $member): ?array
    {
        // Read the counters and their reset operation in one database snapshot.
        $assignment = $member->assignment()->addSelect([
            'quota_reset_id' => MemberAssignmentOperation::query()->select('id')
                ->whereColumn('assignment_id', 'member_assignments.id')
                ->whereIn('action', MemberAssignmentOperation::RESET_ACTIONS)
                ->latest('id')->limit(1),
        ])->first();
        if (! $assignment || $assignment->revoked_at || $assignment->expires_at?->lte(now())) {
            return null;
        }

        $summary = $this->summaries->summary($member->setRelation('assignment', $assignment));
        $quota = $assignment->quotaBytes();
        $remaining = $summary['remaining_bytes'];
        if ($quota === null || $summary['reset_due'] || $remaining > intdiv($quota - 1, 10)) {
            return null;
        }

        $exhausted = $remaining === 0;
        $level = $exhausted ? 'exhausted' : 'low';
        $cycle = $assignment->getAttribute('quota_reset_id') ?? 0;
        $timezone = $summary['settings']->business_timezone;

        return [
            'key' => "quota:{$assignment->id}:{$cycle}:{$level}",
            'text' => implode("\n", [
                $exhausted ? 'nanmonee 流量额度已用尽' : 'nanmonee 流量预警（剩余低于 10%）',
                ...($summary['weekly'] ? [
                    ...$this->periodLines($summary, $timezone),
                    ...$this->statusLines($summary, $timezone),
                ] : [
                    '当前剩余：'.$this->remainingLabel($remaining, $quota),
                    '下次重置：'.$this->nextResetLabel($summary, $timezone, 'Y-m-d H:i'),
                ]),
                '统计时间：'.now($timezone)->format('Y-m-d H:i').'（'.$timezone.'）',
                '查看用量：'.$this->usageUrl(),
            ]),
        ];
    }

    /** @return array{key: string, text: string}|null */
    public function expiryReminder(User $member): ?array
    {
        $assignment = $member->assignment;
        $expires = $assignment?->expires_at;
        $now = CarbonImmutable::now('UTC');
        if ($expires === null || $assignment->revoked_at || $expires->lte($now) || $expires->gt($now->addDays(3))) {
            return null;
        }

        $timezone = SiteResetSetting::findOrFail(1)->business_timezone;

        return [
            'key' => 'expiry:'.$assignment->id.':'.$expires->timestamp,
            'text' => implode("\n", [
                'nanmonee 套餐即将到期',
                '到期时间：'.$expires->setTimezone($timezone)->format('Y-m-d H:i').'（'.$timezone.'）',
                '如需延期，请联系管理员。',
                '查看用量：'.$this->usageUrl(),
            ]),
        ];
    }

    /**
     * @return array{upload: BigInteger, download: BigInteger, total: BigInteger}
     */
    public function dayUsage(int $userId, CarbonImmutable $date): array
    {
        $upload = BigInteger::zero();
        $download = BigInteger::zero();

        // Keep the sum in arbitrary precision: SQL SUM can overflow 64-bit counters.
        foreach (DB::table('traffic_daily_usages')
            ->select('upload_bytes', 'download_bytes')
            ->where('user_id', $userId)
            ->where('usage_date', $date->toDateString())
            ->cursor() as $row) {
            $upload = $upload->plus($row->upload_bytes);
            $download = $download->plus($row->download_bytes);
        }

        return ['upload' => $upload, 'download' => $download, 'total' => $upload->plus($download)];
    }

    /**
     * Format bytes as GiB with two decimals, rounded half-up without floats.
     */
    public function gib(BigInteger|int|string $bytes): string
    {
        $value = $bytes instanceof BigInteger ? $bytes : BigInteger::of($bytes);
        $gib = BigInteger::of(MemberAssignment::BYTES_PER_GIB);
        $hundredths = $value->multipliedBy(100)->plus($gib->quotient(2))->quotient($gib);
        $negative = $hundredths->isNegative();
        $absolute = $hundredths->abs();
        $whole = $absolute->quotient(100);
        $fraction = $absolute->remainder(100)->toInt();
        $digits = (string) $whole;
        $grouped = strrev((string) preg_replace('/(\d{3})(?=\d)/', '$1,', strrev($digits)));

        return ($negative ? '-' : '').$grouped.'.'.str_pad((string) $fraction, 2, '0', STR_PAD_LEFT);
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return list<string>
     */
    private function periodLines(array $summary, string $timezone): array
    {
        $assignment = $summary['assignment'];
        if (! $assignment instanceof MemberAssignment) {
            return ['当前周期已用：—', '当前剩余：—'];
        }

        $used = $this->gib($summary['used_bytes']).' GiB';
        $quotaBytes = $assignment->quotaBytes();
        if ($summary['weekly']) {
            $lines = [
                '本周已用：'.$used,
                '本周剩余：'.($quotaBytes === null ? '不限流量' : $this->remainingLabel($summary['remaining_bytes'], $quotaBytes)),
                '本周重置：'.($summary['weekly_reset_at']?->setTimezone($timezone)->format('Y-m-d H:i') ?? '已撤销'),
            ];
            $window = $summary['five_hour'];
            if ($window !== null) {
                $lines[] = '5 小时已用：'.$this->gib($window['used']).' GiB';
                $lines[] = '5 小时剩余：'.$this->remainingLabel($window['remaining'], $window['quota']);
                $lines[] = '5 小时重置：'.($window['resets_at']?->setTimezone($timezone)->format('Y-m-d H:i:s') ?? '未开始');
            }

            return $lines;
        }
        if ($quotaBytes === null) {
            return ['当前周期已用：'.$used, '当前剩余：不限流量'];
        }

        return [
            '当前周期已用：'.$used,
            '当前剩余：'.$this->remainingLabel($summary['remaining_bytes'], $quotaBytes),
        ];
    }

    /** @return list<string> */
    private function statusLines(array $summary, string $timezone): array
    {
        $lines = ['权益状态：'.$summary['status']];
        if (! $summary['weekly']) {
            $lines[] = '下次重置：'.$this->nextResetLabel($summary, $timezone);
        } elseif (! $summary['active']) {
            $lines[] = $summary['description'];
        }

        return $lines;
    }

    private function remainingLabel(int $remaining, int $quota): string
    {
        $gib = $this->gib($remaining);
        $label = $gib.' GiB';
        if ($remaining > 0 && $gib === '0.00') {
            $label .= '（'.$this->formatInteger($remaining).' 字节）';
        }

        return $label.' / '.$this->gib($quota).' GiB';
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function nextResetLabel(array $summary, string $timezone, string $format = 'Y-m-d'): string
    {
        $assignment = $summary['assignment'];
        if (! $assignment instanceof MemberAssignment) {
            return '—';
        }

        $label = $assignment->next_reset_at?->setTimezone($timezone)->format($format)
            ?? ($assignment->revoked_at ? '已撤销' : ($summary['effective_reset_mode'] === \App\Enums\ResetMode::Never ? '不自动重置' : '待首次检查'));

        if ($summary['reset_due'] && ! $assignment->revoked_at) {
            $label .= '（已到期，待检查）';
        }

        return $label;
    }

    private function usageUrl(): string
    {
        return rtrim((string) config('app.url'), '/').route('usage', absolute: false);
    }

    private function formatInteger(int $value): string
    {
        return strrev((string) preg_replace('/(\d{3})(?=\d)/', '$1,', strrev((string) $value)));
    }
}
