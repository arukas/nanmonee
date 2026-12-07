<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('node_traffic_grants', function (Blueprint $table) {
            $table->foreignId('node_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->timestamp('first_issued_at');
            $table->primary(['node_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('node_traffic_grants');
    }
};
