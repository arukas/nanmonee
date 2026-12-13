<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table): void {
            $table->integer('five_hour_quota_gib')->nullable();
        });
        Schema::table('member_assignments', function (Blueprint $table): void {
            $table->timestamp('five_hour_started_at')->nullable();
            $table->bigInteger('five_hour_used_bytes')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('member_assignments', function (Blueprint $table): void {
            $table->dropColumn(['five_hour_started_at', 'five_hour_used_bytes']);
        });
        Schema::table('plans', function (Blueprint $table): void {
            $table->dropColumn('five_hour_quota_gib');
        });
    }
};
