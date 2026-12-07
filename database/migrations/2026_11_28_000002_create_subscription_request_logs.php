<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('subscription_request_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_legacy');
            $table->string('format', 16)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 512);
            $table->unsignedSmallInteger('status');
            $table->timestamp('requested_at');
            $table->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_request_logs');
    }
};
