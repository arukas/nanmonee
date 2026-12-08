<?php

namespace App\Services\Telegram;

use App\Models\TelegramBinding;
use App\Models\TelegramDelivery;
use App\Models\TelegramSetting;
use Closure;

class TelegramMemberReminderService
{
    public function __construct(
        private readonly TelegramUsageService $usage,
        private readonly TelegramDeliveryService $deliveries,
    ) {
    }

    public function quotaAlerts(): int
    {
        return $this->run(TelegramDelivery::KIND_QUOTA_ALERT, $this->usage->quotaAlert(...));
    }

    public function expiryReminders(): int
    {
        return $this->run(TelegramDelivery::KIND_EXPIRY_REMINDER, $this->usage->expiryReminder(...));
    }

    private function run(string $kind, Closure $message): int
    {
        $settings = TelegramSetting::current();
        if (! config('telegram.enabled') || ! $settings->is_enabled || ! $settings->bot_id || ! $settings->hasToken()) {
            return 0;
        }

        $created = 0;
        $column = TelegramBinding::NOTIFICATION_PREFERENCES[$kind]['column'];
        TelegramBinding::query()->where($column, true)
            ->with('user')->eachById(function (TelegramBinding $binding) use ($kind, $message, $settings, &$created): void {
                if (! $binding->user?->is_active) {
                    return;
                }

                $alert = $message($binding->user);
                if ($alert === null) {
                    return;
                }

                $delivery = $this->deliveries->queuePrivatePush($settings, $binding, $kind, $alert['key'], $alert['text']);
                $created += (int) $delivery->wasRecentlyCreated;
            });

        return $created;
    }
}
