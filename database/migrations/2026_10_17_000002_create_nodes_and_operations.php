<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('nodes', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('profile', 64);
            $table->string('server_address', 253);
            $table->unsignedSmallInteger('port');
            $table->string('server_name', 253);
            $table->string('handshake_address', 253);
            $table->unsignedSmallInteger('handshake_port');
            $table->text('reality_private_key');
            $table->string('reality_public_key', 43);
            $table->text('reality_short_id');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(false);
            $table->timestamps();
            $table->index(['sort_order', 'id']);
        });

        Schema::create('access_group_node', function (Blueprint $table) {
            $table->foreignId('node_id')->constrained()->restrictOnDelete();
            $table->foreignId('access_group_id')->constrained()->restrictOnDelete();
            $table->primary(['node_id', 'access_group_id']);
        });

        Schema::create('node_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('node_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->json('values_before')->nullable();
            $table->json('values_after');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('node_operations');
        Schema::dropIfExists('access_group_node');
        Schema::dropIfExists('nodes');
    }
};
