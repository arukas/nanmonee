<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->string('handshake_address', 253)->nullable()->change();
            $table->unsignedSmallInteger('handshake_port')->nullable()->change();
            $table->text('reality_private_key')->nullable()->change();
            $table->string('reality_public_key', 43)->nullable()->change();
            $table->text('reality_short_id')->nullable()->change();
            $table->string('tls_certificate_path', 1024)->nullable();
            $table->string('tls_private_key_path', 1024)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('nodes')->whereIn('profile', ['xboard_node_113_singbox_hysteria2', 'xboard_node_113_singbox_anytls', 'xboard_node_113_singbox_tuic'])->exists()) {
            throw new RuntimeException('Certificate TLS nodes must be removed before rolling back their schema.');
        }
        Schema::table('nodes', function (Blueprint $table): void {
            $table->string('handshake_address', 253)->nullable(false)->change();
            $table->unsignedSmallInteger('handshake_port')->nullable(false)->change();
            $table->text('reality_private_key')->nullable(false)->change();
            $table->string('reality_public_key', 43)->nullable(false)->change();
            $table->text('reality_short_id')->nullable(false)->change();
            $table->dropColumn(['tls_certificate_path', 'tls_private_key_path']);
        });
    }
};
