<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('telegram_bindings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->bigInteger('telegram_user_id')->unique();
            $table->bigInteger('chat_id')->unique();
            $table->boolean('daily_enabled')->default(true);
            $table->boolean('announcement_enabled')->default(true);
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
        });

        Schema::create('telegram_binding_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->bigInteger('telegram_user_id')->nullable();
            $table->bigInteger('chat_id')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('scanned_at')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_binding_tickets');
        Schema::dropIfExists('telegram_bindings');
    }
};
