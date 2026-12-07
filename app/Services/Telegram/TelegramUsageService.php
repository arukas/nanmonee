<?php

namespace App\Services\Telegram;

use App\Models\MemberAssignment;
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
            '权益状态：'.$summary['status'],
            '下次重置：'.$this->nextResetLabel($summary, $timezone),
            '余额统计时间：'.now($timezone)->format('Y-m-d H:i').'（'.$timezone.'）',
            '',
            '仅统计面板已入账流量。查看详情：'.url('/usage'),
        ];

        return implode("\n", $lines);
    }

    public function usageText(User $member): string
    {
        $summary = $this->summaries->summary($member);
        $timezone = $summary['settings']->business_timezone;
        $today = CarbonImmutable::today($timezone);
        $usage = $this->dayUsage($member->id, $today);

        return implode("\n", [
            'nanmonee 用量查询',
            '统计时间：'.now($timezone)->format('Y-m-d H:i').'（'.$timezone.'）',
            '',
            '今日已用：'.$this->gib($usage['total']).' GiB（'.$today->toDateString().'）',
            '今日上传：'.$this->gib($usage['upload']).' GiB',
            '今日下载：'.$this->gib($usage['download']).' GiB',
            '',
            ...$this->periodLines($summary, $timezone),
            '权益状态：'.$summary['status'],
            '下次重置：'.$this->nextResetLabel($summary, $timezone),
            '',
            '仅统计面板已入账流量。查看详情：'.url('/usage'),
        ]);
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
        if ($quotaBytes === null) {
            return ['当前周期已用：'.$used, '当前剩余：不限流量'];
        }

        $remaining = $summary['remaining_bytes'];
        $remainingText = $this->gib($remaining).' GiB';
        if ($remaining > 0 && $this->gib($remaining) === '0.00') {
            $remainingText .= '（'.$this->formatInteger($remaining).' 字节）';
        }

        return [
            '当前周期已用：'.$used,
            '当前剩余：'.$remainingText.' / '.$this->gib($quotaBytes).' GiB',
        ];
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function nextResetLabel(array $summary, string $timezone): string
    {
        $assignment = $summary['assignment'];
        if (! $assignment instanceof MemberAssignment) {
            return '—';
        }

        $label = $assignment->next_reset_at?->setTimezone($timezone)->format('Y-m-d')
            ?? ($assignment->revoked_at ? '已撤销' : ($summary['effective_reset_mode'] === \App\Enums\ResetMode::Never ? '不自动重置' : '待首次检查'));

        if ($summary['reset_due'] && ! $assignment->revoked_at) {
            $label .= '（已到期，待检查）';
        }

        return $label;
    }

    private function formatInteger(int $value): string
    {
        return strrev((string) preg_replace('/(\d{3})(?=\d)/', '$1,', strrev((string) $value)));
    }
}
