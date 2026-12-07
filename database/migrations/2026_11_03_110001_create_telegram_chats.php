<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('telegram_chats', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('chat_id')->unique();
            $table->string('type', 20);
            $table->string('title', 255)->nullable();
            $table->string('username', 64)->nullable();
            $table->string('bot_status', 20)->default('unknown');
            $table->boolean('can_post_messages')->default(false);
            $table->bigInteger('migrated_to_chat_id')->nullable();
            $table->string('source', 20)->default('discovered');
            $table->timestamp('last_event_at')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->string('last_error_code', 40)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_chats');
    }
};
