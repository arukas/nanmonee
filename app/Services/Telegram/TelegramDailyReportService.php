<?php

namespace App\Services\Telegram;

use App\Models\SiteResetSetting;
use App\Models\TelegramBinding;
use App\Models\TelegramDelivery;
use App\Models\TelegramSetting;
use Carbon\CarbonImmutable;

/**
 * Creates one daily usage delivery per binding and report date at the site's
 * configured local time. Queueing is best effort; delivery stays replayable.
 */
class TelegramDailyReportService
{
    public function __construct(
        private readonly TelegramUsageService $usage,
        private readonly TelegramDeliveryService $deliveries,
    ) {
    }

    /**
     * @return array{report_date: string|null, created: int, skipped: bool}
     */
    public function run(): array
    {
        $settings = TelegramSetting::current();
        if (! config('telegram.enabled') || ! $settings->is_enabled || ! $settings->hasToken()) {
            return ['report_date' => null, 'created' => 0, 'skipped' => true];
        }

        $site = SiteResetSetting::findOrFail(1);
        $timezone = $site->business_timezone;
        $local = CarbonImmutable::now($timezone);
        $scheduled = CarbonImmutable::parse($local->toDateString().' '.$settings->daily_report_time, $timezone);
        if ($local->lt($scheduled)) {
            return ['report_date' => null, 'created' => 0, 'skipped' => true];
        }

        $reportDate = $local->subDay()->startOfDay();
        $date = $reportDate->toDateString();
        $this->cancelSuperseded($settings->bot_id, $date);

        $created = 0;
        TelegramBinding::query()
            ->with('user')
            ->where('daily_enabled', true)
            ->chunkById(200, function ($bindings) use ($settings, $site, $reportDate, $timezone, &$created): void {
                foreach ($bindings as $binding) {
                    if ($binding->user === null || ! $binding->user->is_active) {
                        continue;
                    }

                    if ($binding->created_at !== null && $binding->created_at->setTimezone($timezone)->gt($reportDate->endOfDay())) {
                        continue;
                    }

                    $delivery = TelegramDelivery::query()->firstOrCreate(
                        ['dedupe_key' => $this->dedupeKey($settings->bot_id, $binding->id, $reportDate)],
                        [
                            'bot_id' => $settings->bot_id,
                            'kind' => TelegramDelivery::KIND_DAILY,
                            'chat_id' => $binding->chat_id,
                            'binding_id' => $binding->id,
                            'binding_version' => $binding->version,
                            'setting_version' => $settings->version,
                            'report_date' => $reportDate->toDateString(),
                            'text' => $this->usage->dailyText($binding, $reportDate, $site),
                            'status' => TelegramDelivery::STATUS_PENDING,
                        ],
                    );

                    if (! $delivery->wasRecentlyCreated) {
                        continue;
                    }

                    $created++;
                    $this->deliveries->enqueue($delivery);
                }
            });

        return ['report_date' => $date, 'created' => $created, 'skipped' => false];
    }

    private function cancelSuperseded(?int $botId, string $date): void
    {
        TelegramDelivery::query()
            ->where('bot_id', $botId)
            ->where('kind', TelegramDelivery::KIND_DAILY)
            ->where('report_date', '!=', $date)
            ->whereIn('status', [TelegramDelivery::STATUS_PENDING, TelegramDelivery::STATUS_SENDING])
            ->update([
                'status' => TelegramDelivery::STATUS_CANCELLED,
                'error_code' => 'superseded',
                'updated_at' => now(),
            ]);
    }

    private function dedupeKey(?int $botId, int $bindingId, CarbonImmutable $date): string
    {
        return 'daily:'.($botId ?? 0).':'.$bindingId.':'.$date->toDateString();
    }
}
