<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramBindingService;
use App\Services\Telegram\TelegramDeliveryService;
use Illuminate\Console\Command;

class ScanTelegramDeliveries extends Command
{
    protected $signature = 'telegram:scan';

    protected $description = 'Recover pending Telegram deliveries whose queue push was lost';

    public function handle(TelegramDeliveryService $deliveries, TelegramBindingService $bindings): int
    {
        $result = $deliveries->scan();
        $pruned = $bindings->pruneTickets();
        $this->info('Telegram deliveries scanned: '.$result['queued'].' queued, '.$result['unknown'].' marked unknown; '.$pruned.' stale tickets pruned.');

        return self::SUCCESS;
    }
}
