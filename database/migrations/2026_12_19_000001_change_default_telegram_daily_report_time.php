<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('telegram_settings', function (Blueprint $table): void {
            $table->string('daily_report_time', 5)->default('00:00')->change();
        });

        DB::table('telegram_settings')
            ->where('daily_report_time', '09:00')
            ->update([
                'daily_report_time' => '00:00',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        Schema::table('telegram_settings', function (Blueprint $table): void {
            $table->string('daily_report_time', 5)->default('09:00')->change();
        });

        DB::table('telegram_settings')
            ->where('daily_report_time', '00:00')
            ->update([
                'daily_report_time' => '09:00',
                'updated_at' => now(),
            ]);
    }
};
