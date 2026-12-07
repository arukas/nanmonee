<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * The two agent-upgrade actions ("upgrade_requested", "upgrade_cancelled")
     * are seventeen characters, one more than `vps_operations.action` allowed.
     *
     * SQLite ignores a declared length, so the whole suite passed; PostgreSQL
     * rejected the row with "value too long for type character varying(16)".
     * Because the audit row is written in the same transaction as the request,
     * every upgrade request rolled back with a 500 before it could record a
     * target - the feature was unusable in production with green tests.
     *
     * Every operation table is widened together so the next long action cannot
     * reintroduce the same mismatch in a different table. Each call is written
     * out rather than looped so the table name stays literal in the migration.
     */
    private const array WIDTHS = [
        'plan_operations' => 16,
        'member_assignment_operations' => 16,
        'access_group_operations' => 16,
        'announcement_operations' => 16,
        'node_operations' => 16,
        'vps_operations' => 16,
        'telegram_setting_operations' => 24,
    ];

    public function up(): void
    {
        Schema::table('plan_operations', function (Blueprint $table): void {
            $table->string('action', 32)->change();
        });
        Schema::table('member_assignment_operations', function (Blueprint $table): void {
            $table->string('action', 32)->change();
        });
        Schema::table('access_group_operations', function (Blueprint $table): void {
            $table->string('action', 32)->change();
        });
        Schema::table('announcement_operations', function (Blueprint $table): void {
            $table->string('action', 32)->change();
        });
        Schema::table('node_operations', function (Blueprint $table): void {
            $table->string('action', 32)->change();
        });
        Schema::table('vps_operations', function (Blueprint $table): void {
            $table->string('action', 32)->change();
        });
        Schema::table('telegram_setting_operations', function (Blueprint $table): void {
            $table->string('action', 32)->change();
        });
    }

    public function down(): void
    {
        // Shortening the column would truncate the audit trail, which the panel
        // cannot rebuild, so refuse instead of losing the tail of it.
        foreach (self::WIDTHS as $table => $width) {
            throw_if(
                DB::table($table)->whereRaw('length(action) > ?', [$width])->exists(),
                RuntimeException::class,
                "表 {$table} 存在超过 {$width} 字符的审计动作，回退会截断历史记录。",
            );
        }

        Schema::table('plan_operations', function (Blueprint $table): void {
            $table->string('action', 16)->change();
        });
        Schema::table('member_assignment_operations', function (Blueprint $table): void {
            $table->string('action', 16)->change();
        });
        Schema::table('access_group_operations', function (Blueprint $table): void {
            $table->string('action', 16)->change();
        });
        Schema::table('announcement_operations', function (Blueprint $table): void {
            $table->string('action', 16)->change();
        });
        Schema::table('node_operations', function (Blueprint $table): void {
            $table->string('action', 16)->change();
        });
        Schema::table('vps_operations', function (Blueprint $table): void {
            $table->string('action', 16)->change();
        });
        Schema::table('telegram_setting_operations', function (Blueprint $table): void {
            $table->string('action', 24)->change();
        });
    }
};
