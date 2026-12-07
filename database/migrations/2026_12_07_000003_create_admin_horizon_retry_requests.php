<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('admin_horizon_retry_requests', function (Blueprint $table): void {
            $table->string('job_id', 64)->primary();
            $table->foreignUuid('admin_mcp_call_id')->nullable()->constrained('admin_mcp_calls')->restrictOnDelete();
            $table->unsignedBigInteger('actor_id');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_horizon_retry_requests');
    }
};
