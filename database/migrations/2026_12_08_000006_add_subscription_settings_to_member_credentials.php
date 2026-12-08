<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::table('member_credentials', function (Blueprint $table): void {
            $table->json('subscription_formats')->nullable();
            $table->string('age_public_key', 62)->nullable();
            $table->boolean('substore_encrypted')->default(false);
            $table->unsignedInteger('settings_version')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('member_credentials', fn (Blueprint $table) => $table->dropColumn([
            'subscription_formats', 'age_public_key', 'substore_encrypted', 'settings_version',
        ]));
    }
};
