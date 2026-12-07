<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('admin_mcp_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 80);
            $table->string('prefix', 15);
            $table->char('token_hash', 64)->unique();
            $table->json('scopes');
            $table->unsignedInteger('auth_version');
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('admin_mcp_calls', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignId('admin_mcp_token_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('actor_id');
            $table->string('tool', 64);
            $table->string('target_id', 64)->nullable();
            $table->string('result_code', 32);
            $table->timestamps();
            $table->index(['actor_id', 'id']);
            $table->index(['admin_mcp_token_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_mcp_calls');
        Schema::dropIfExists('admin_mcp_tokens');
    }
};
