<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramMemberReminderService;
use Illuminate\Console\Command;

class SendTelegramQuotaAlerts extends Command
{
    protected $signature = 'telegram:quota-alerts';

    protected $description = 'Queue low and exhausted Telegram quota alerts';

    public function handle(TelegramMemberReminderService $alerts): int
    {
        $this->info('Telegram quota alerts: '.$alerts->quotaAlerts().' created.');

        return self::SUCCESS;
    }
}
