<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('nodes', function (Blueprint $table): void {
            $table->json('outbound_rules')->nullable();
        });
        Schema::create('site_outbound_settings', function (Blueprint $table): void {
            $table->id();
            $table->json('outbound_rules');
            $table->timestamps();
        });
        DB::table('site_outbound_settings')->insert([
            'id' => 1, 'outbound_rules' => '[]', 'created_at' => now(), 'updated_at' => now(),
        ]);
        Schema::create('site_outbound_setting_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('setting_id')->constrained('site_outbound_settings')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 32);
            $table->json('values_before');
            $table->json('values_after');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_outbound_setting_operations');
        Schema::dropIfExists('site_outbound_settings');
        Schema::table('nodes', fn (Blueprint $table) => $table->dropColumn('outbound_rules'));
    }
};
