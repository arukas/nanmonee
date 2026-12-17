<?php

use Illuminate\Foundation\Inspiring;
use App\Console\Commands\ResetDueUsage;
use App\Console\Commands\RefreshVpsNetworks;
use App\Console\Commands\RenewDueCertificates;
use App\Console\Commands\ScanTelegramDeliveries;
use App\Console\Commands\SendTelegramDailyReports;
use App\Console\Commands\SendTelegramExpiryReminders;
use App\Console\Commands\SendTelegramQuotaAlerts;
use App\Console\Commands\SyncMihomoRuleSets;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('horizon:snapshot')->name('horizon:snapshot')->everyFiveMinutes();
Schedule::command(ResetDueUsage::class)->name('usage:reset-due')->hourly()->withoutOverlapping(60);
Schedule::command(ScanTelegramDeliveries::class)->name('telegram:scan')->everyMinute()->withoutOverlapping(5);
Schedule::command(SendTelegramDailyReports::class)->name('telegram:daily-report')->everyMinute()->withoutOverlapping(5);
Schedule::command(SendTelegramQuotaAlerts::class)->name('telegram:quota-alerts')->everyMinute()->withoutOverlapping(5);
Schedule::command(SendTelegramExpiryReminders::class)->name('telegram:expiry-reminders')->everyMinute()->withoutOverlapping(5);
Schedule::command(RefreshVpsNetworks::class)->name('vps:refresh-network')->everySixHours()->withoutOverlapping(5);
Schedule::command(RenewDueCertificates::class)->name('certificates:renew-due')->hourly()->withoutOverlapping(15);
Schedule::command(SyncMihomoRuleSets::class)->name('rules:sync-mihomo')->dailyAt('04:15')->withoutOverlapping(15);
