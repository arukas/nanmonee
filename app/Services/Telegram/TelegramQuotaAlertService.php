<?php

namespace App\Services\Telegram;

use App\Models\TelegramBinding;
use App\Models\TelegramDelivery;
use App\Models\TelegramSetting;

class TelegramQuotaAlertService
{
    public function __construct(
        private readonly TelegramUsageService $usage,
        private readonly TelegramDeliveryService $deliveries,
    ) {
    }

    public function run(): int
    {
        $settings = TelegramSetting::current();
        if (! config('telegram.enabled') || ! $settings->is_enabled || ! $settings->bot_id || ! $settings->hasToken()) {
            return 0;
        }

        $created = 0;
        TelegramBinding::query()->where('quota_alerts_enabled', true)
            ->with('user')->eachById(function (TelegramBinding $binding) use ($settings, &$created): void {
                if (! $binding->user?->is_active) {
                    return;
                }

                $alert = $this->usage->quotaAlert($binding->user);
                if ($alert === null) {
                    return;
                }

                $delivery = TelegramDelivery::query()->firstOrCreate(['dedupe_key' => $alert['key']], [
                    'bot_id' => $settings->bot_id,
                    'kind' => TelegramDelivery::KIND_QUOTA_ALERT,
                    'chat_id' => $binding->chat_id,
                    'binding_id' => $binding->id,
                    'setting_version' => $settings->version,
                    'text' => $alert['text'],
                    'status' => TelegramDelivery::STATUS_PENDING,
                ]);

                if ($delivery->wasRecentlyCreated) {
                    $created++;
                    $this->deliveries->enqueue($delivery);
                }
            });

        return $created;
    }
}
