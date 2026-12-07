<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('vps', function (Blueprint $table): void {
            $table->json('network_snapshot')->nullable();
            $table->json('network_measurement')->nullable();
            $table->timestamp('network_measured_at')->nullable();
            $table->string('network_probe_token_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vps', function (Blueprint $table): void {
            $table->dropColumn(['network_snapshot', 'network_measurement', 'network_measured_at', 'network_probe_token_hash']);
        });
    }
};
