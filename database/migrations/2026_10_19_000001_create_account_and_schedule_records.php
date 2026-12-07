<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('user_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('action', 32);
            $table->json('values_before')->nullable();
            $table->json('values_after');
            $table->timestamp('created_at')->index();
        });

        Schema::create('scheduled_task_failures', function (Blueprint $table) {
            $table->id();
            $table->string('task', 32);
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_task_failures');
        Schema::dropIfExists('user_operations');
    }
};
