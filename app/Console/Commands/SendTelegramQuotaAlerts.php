<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramQuotaAlertService;
use Illuminate\Console\Command;

class SendTelegramQuotaAlerts extends Command
{
    protected $signature = 'telegram:quota-alerts';

    protected $description = 'Queue low and exhausted Telegram quota alerts';

    public function handle(TelegramQuotaAlertService $alerts): int
    {
        $this->info('Telegram quota alerts: '.$alerts->run().' created.');

        return self::SUCCESS;
    }
}
