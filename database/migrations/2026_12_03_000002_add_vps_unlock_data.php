<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('vps', function (Blueprint $table): void {
            $table->json('unlock_snapshot')->nullable();
            $table->timestamp('unlock_checked_at')->nullable();
            $table->timestamp('unlock_check_requested_at')->nullable();
        });

        Schema::table('nodes', function (Blueprint $table): void {
            $table->string('unlock_protocol', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn('unlock_protocol');
        });

        Schema::table('vps', function (Blueprint $table): void {
            $table->dropColumn(['unlock_snapshot', 'unlock_checked_at', 'unlock_check_requested_at']);
        });
    }
};
