<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('member_credentials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->restrictOnDelete();
            $table->text('connection_uuid');
            $table->text('subscription_token');
            $table->char('subscription_token_hash', 64)->unique();
            $table->unsignedInteger('connection_version');
            $table->unsignedInteger('subscription_version');
            $table->timestamp('connection_rotated_at');
            $table->timestamp('subscription_rotated_at');
            $table->timestamps();
        });

        Schema::create('member_credential_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('credential_id')->constrained('member_credentials')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 32);
            $table->json('values_before')->nullable();
            $table->json('values_after');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_credential_operations');
        Schema::dropIfExists('member_credentials');
    }
};
