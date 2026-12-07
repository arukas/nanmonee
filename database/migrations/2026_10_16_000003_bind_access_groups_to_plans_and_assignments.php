<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::create('access_group_plan', function (Blueprint $table) {
            $table->foreignId('plan_id')->constrained()->restrictOnDelete();
            $table->foreignId('access_group_id')->constrained()->restrictOnDelete();
            $table->primary(['plan_id', 'access_group_id']);
        });

        Schema::create('access_group_member_assignment', function (Blueprint $table) {
            $table->foreignId('member_assignment_id')->constrained()->restrictOnDelete();
            $table->foreignId('access_group_id')->constrained()->restrictOnDelete();
            $table->primary(['member_assignment_id', 'access_group_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_group_member_assignment');
        Schema::dropIfExists('access_group_plan');
    }
};
