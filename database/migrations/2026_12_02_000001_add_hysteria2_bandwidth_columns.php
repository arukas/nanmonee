<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->unsignedInteger('hysteria2_up_mbps')->nullable();
            $table->unsignedInteger('hysteria2_down_mbps')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('nodes', fn (Blueprint $table) => $table->dropColumn(['hysteria2_up_mbps', 'hysteria2_down_mbps']));
    }
};
