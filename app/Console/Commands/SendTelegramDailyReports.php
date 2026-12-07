<?php

namespace App\Console\Commands;

use App\Services\Telegram\TelegramDailyReportService;
use Illuminate\Console\Command;

class SendTelegramDailyReports extends Command
{
    protected $signature = 'telegram:daily-report';

    protected $description = 'Create the latest due Telegram daily usage report';

    public function handle(TelegramDailyReportService $reports): int
    {
        $result = $reports->run();

        if ($result['skipped']) {
            $this->info('Telegram daily report is not due or the service is disabled.');

            return self::SUCCESS;
        }

        $this->info('Telegram daily reports: '.$result['created'].' created for '.$result['report_date'].'.');

        return self::SUCCESS;
    }
}
