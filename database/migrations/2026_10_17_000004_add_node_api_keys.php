<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table) {
            $table->text('api_key')->nullable();
            $table->char('api_key_hash', 64)->nullable()->unique();
            $table->unsignedInteger('api_key_version')->default(0);
            $table->timestamp('api_key_rotated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('nodes', function (Blueprint $table) {
            $table->dropUnique(['api_key_hash']);
            $table->dropColumn(['api_key', 'api_key_hash', 'api_key_version', 'api_key_rotated_at']);
        });
    }
};
