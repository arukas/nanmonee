<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('site_reset_settings', function (Blueprint $table) {
            $table->json('subscription_domains')->nullable();
            $table->boolean('prefer_subscription_domain')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('site_reset_settings', function (Blueprint $table) {
            $table->dropColumn(['subscription_domains', 'prefer_subscription_domain']);
        });
    }
};
