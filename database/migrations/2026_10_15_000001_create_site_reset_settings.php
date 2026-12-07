<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('site_reset_settings', function (Blueprint $table) {
            $table->id();
            $table->string('default_reset_mode', 32);
            $table->string('business_timezone', 64);
            $table->timestamps();
        });

        DB::table('site_reset_settings')->insert([
            'id' => 1,
            'default_reset_mode' => 'monthly_first_day',
            'business_timezone' => 'Asia/Singapore',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('site_reset_setting_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('setting_id')->constrained('site_reset_settings')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->json('values_before');
            $table->json('values_after');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_reset_setting_operations');
        Schema::dropIfExists('site_reset_settings');
    }
};
