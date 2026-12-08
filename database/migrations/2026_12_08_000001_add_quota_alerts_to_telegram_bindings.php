<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('telegram_bindings', function (Blueprint $table): void {
            $table->boolean('quota_alerts_enabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('telegram_bindings', function (Blueprint $table): void {
            $table->dropColumn('quota_alerts_enabled');
        });
    }
};
