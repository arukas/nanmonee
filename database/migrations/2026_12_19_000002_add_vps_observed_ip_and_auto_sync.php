<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('vps', function (Blueprint $table): void {
            $table->boolean('auto_sync_public_address')->default(true);
            $table->string('observed_ip', 45)->nullable();
            $table->timestamp('observed_ip_since')->nullable();
            $table->timestamp('observed_ip_at')->nullable();
        });

        Schema::table('nodes', function (Blueprint $table): void {
            $table->string('last_seen_ip', 45)->nullable();
        });

        Schema::table('vps_operations', function (Blueprint $table): void {
            $table->foreignId('actor_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('vps_operations')->whereNull('actor_id')->exists()) {
            throw new RuntimeException('已有系统自动同步公网地址记录，不能将操作者改回必填并丢失历史。');
        }

        Schema::table('vps_operations', function (Blueprint $table): void {
            $table->foreignId('actor_id')->nullable(false)->change();
        });

        Schema::table('nodes', function (Blueprint $table): void {
            $table->dropColumn('last_seen_ip');
        });

        Schema::table('vps', function (Blueprint $table): void {
            $table->dropColumn(['auto_sync_public_address', 'observed_ip', 'observed_ip_since', 'observed_ip_at']);
        });
    }
};
