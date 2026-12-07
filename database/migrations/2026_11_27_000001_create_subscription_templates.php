<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('subscription_templates', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('format', 16);
            $table->text('body');
            $table->unique(['user_id', 'format']);
        });

        DB::statement('CREATE UNIQUE INDEX subscription_templates_default_unique ON subscription_templates (format) WHERE user_id IS NULL');
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_templates');
    }
};
