<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('telegram_settings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('bot_id')->nullable()->index();
            $table->string('bot_username', 64)->nullable();
            $table->string('bot_name', 120)->nullable();
            $table->text('token')->nullable();
            $table->text('webhook_secret')->nullable();
            $table->string('webhook_url', 255)->nullable();
            $table->boolean('is_enabled')->default(false);
            $table->string('daily_report_time', 5)->default('09:00');
            $table->unsignedBigInteger('announcement_chat_id')->nullable();
            $table->string('announcement_chat_title', 255)->nullable();
            $table->string('announcement_chat_type', 32)->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('verified_at')->nullable();
            $table->string('last_error_code', 40)->nullable();
            $table->timestamps();
        });

        DB::table('telegram_settings')->insert([
            'id' => 1,
            'is_enabled' => false,
            'daily_report_time' => '09:00',
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('telegram_setting_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('setting_id')->constrained('telegram_settings')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 24);
            $table->json('values_before')->nullable();
            $table->json('values_after');
            $table->timestamp('created_at');
        });

        Schema::create('telegram_updates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('bot_id');
            $table->unsignedBigInteger('update_id');
            $table->string('kind', 32);
            $table->timestamp('created_at');
            $table->unique(['bot_id', 'update_id']);
        });

        Schema::create('telegram_deliveries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('bot_id')->nullable();
            $table->string('kind', 16);
            $table->string('dedupe_key', 191)->unique();
            $table->unsignedBigInteger('chat_id');
            $table->unsignedBigInteger('binding_id')->nullable();
            $table->unsignedInteger('binding_version')->nullable();
            $table->unsignedInteger('setting_version')->nullable();
            $table->date('report_date')->nullable();
            $table->unsignedBigInteger('announcement_id')->nullable();
            $table->unsignedBigInteger('announcement_operation_id')->nullable();
            $table->text('text');
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedBigInteger('telegram_message_id')->nullable();
            $table->string('error_code', 40)->nullable();
            $table->timestamps();
            $table->index(['status', 'id']);
            $table->index(['kind', 'report_date']);
            $table->index(['announcement_id', 'announcement_operation_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('telegram_deliveries');
        Schema::dropIfExists('telegram_updates');
        Schema::dropIfExists('telegram_setting_operations');
        Schema::dropIfExists('telegram_settings');
    }
};
