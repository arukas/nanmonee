<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('admin_mcp_calls', function (Blueprint $table): void {
            $table->char('idempotency_key_hash', 64)->nullable();
            $table->char('request_hash', 64)->nullable();
            $table->json('result')->nullable();
            $table->unique(['admin_mcp_token_id', 'idempotency_key_hash'], 'admin_mcp_calls_token_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('admin_mcp_calls', function (Blueprint $table): void {
            $table->dropUnique('admin_mcp_calls_token_key_unique');
            $table->dropColumn(['idempotency_key_hash', 'request_hash', 'result']);
        });
    }
};
