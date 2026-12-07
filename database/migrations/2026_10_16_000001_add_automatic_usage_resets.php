<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('member_assignments', function (Blueprint $table) {
            $table->timestamp('next_reset_at')->nullable()->index();
            $table->date('last_reset_period')->nullable();
        });
        Schema::table('member_assignment_operations', function (Blueprint $table) {
            $table->foreignId('actor_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('member_assignment_operations')->whereNull('actor_id')->exists()) {
            throw new RuntimeException('已有系统重置记录，不能将操作者改回必填并丢失历史。');
        }
        Schema::table('member_assignment_operations', function (Blueprint $table) {
            $table->foreignId('actor_id')->nullable(false)->change();
        });
        Schema::table('member_assignments', function (Blueprint $table) {
            $table->dropIndex(['next_reset_at']);
            $table->dropColumn(['next_reset_at', 'last_reset_period']);
        });
    }
};
