<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('probe_targets', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 64);
            // icmp, tcp, http, https — the node decides how to dial each one.
            $table->string('type', 8);
            // Host or host:port. Never a full URL path: http(s) uses the scheme
            // implied by the type plus this host[:port] value.
            $table->string('target', 255);
            $table->unsignedSmallInteger('interval_seconds')->default(60);
            $table->unsignedSmallInteger('timeout_ms')->default(3000);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
            $table->unique(['type', 'target']);
        });

        Schema::create('probe_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('probe_target_id')->constrained()->cascadeOnDelete();
            $table->foreignId('node_id')->constrained()->cascadeOnDelete();
            // Null means the probe failed; error carries why.
            $table->unsignedInteger('latency_ms')->nullable();
            $table->string('error', 120)->nullable();
            $table->timestamp('sampled_at');
            $table->timestamps();

            $table->unique(['probe_target_id', 'node_id']);
            $table->index('sampled_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('probe_results');
        Schema::dropIfExists('probe_targets');
    }
};
