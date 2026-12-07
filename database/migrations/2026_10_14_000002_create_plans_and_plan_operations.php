<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->integer('quota_gib')->nullable();
            $table->string('reset_mode', 32);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('plan_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->json('values_before')->nullable();
            $table->json('values_after');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_operations');
        Schema::dropIfExists('plans');
    }
};
