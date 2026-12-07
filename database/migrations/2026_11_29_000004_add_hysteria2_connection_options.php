<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->string('hysteria2_ports', 11)->nullable();
            $table->text('hysteria2_obfs_password')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('nodes', fn (Blueprint $table) => $table->dropColumn(['hysteria2_ports', 'hysteria2_obfs_password']));
    }
};
