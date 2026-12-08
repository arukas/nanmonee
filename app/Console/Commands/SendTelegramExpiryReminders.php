<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramMemberReminderService;
use Illuminate\Console\Command;

class SendTelegramExpiryReminders extends Command
{
    protected $signature = 'telegram:expiry-reminders';

    protected $description = 'Queue Telegram plan expiry reminders';

    public function handle(TelegramMemberReminderService $reminders): int
    {
        $this->info('Telegram expiry reminders: '.$reminders->expiryReminders().' created.');

        return self::SUCCESS;
    }
}
