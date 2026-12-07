<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('node_traffic_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('node_id')->constrained()->restrictOnDelete();
            $table->string('batch_id', 32);
            $table->string('payload_hash', 64);
            $table->unsignedBigInteger('sampled_from');
            $table->unsignedBigInteger('sampled_to');
            $table->timestamp('received_at');
            $table->date('usage_date');
            $table->string('business_timezone', 64);
            $table->json('entries');
            $table->unique(['node_id', 'batch_id']);
        });

        Schema::create('traffic_daily_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('node_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->date('usage_date');
            $table->unsignedBigInteger('upload_bytes')->default(0);
            $table->unsignedBigInteger('download_bytes')->default(0);
            $table->unique(['usage_date', 'node_id', 'user_id']);
            $table->index(['user_id', 'usage_date']);
            $table->index(['node_id', 'usage_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('traffic_daily_usages');
        Schema::dropIfExists('node_traffic_batches');
    }
};
