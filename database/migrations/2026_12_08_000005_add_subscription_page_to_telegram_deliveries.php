<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('telegram_deliveries', function (Blueprint $table): void {
            $table->unsignedInteger('subscription_page')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('telegram_deliveries', function (Blueprint $table): void {
            $table->dropColumn('subscription_page');
        });
    }
};
