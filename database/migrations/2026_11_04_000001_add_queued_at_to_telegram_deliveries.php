<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('telegram_deliveries', function (Blueprint $table) {
            $table->timestamp('queued_at')->nullable()->after('attempts');
        });
    }

    public function down(): void
    {
        Schema::table('telegram_deliveries', function (Blueprint $table) {
            $table->dropColumn('queued_at');
        });
    }
};
