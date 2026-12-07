<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        Schema::dropIfExists('access_group_member_assignment');

        Schema::table('member_assignments', function (Blueprint $table): void {
            $table->dropColumn(['plan_name', 'quota_bytes', 'reset_mode']);
        });
    }

    public function down(): void
    {
        Schema::table('member_assignments', function (Blueprint $table): void {
            $table->string('plan_name', 100)->default('');
            $table->unsignedBigInteger('quota_bytes')->nullable();
            $table->string('reset_mode', 32)->default('site_default');
        });

        $plans = DB::table('plans')->get()->keyBy('id');
        foreach (DB::table('member_assignments')->get() as $assignment) {
            $plan = $plans[$assignment->plan_id] ?? null;
            if ($plan) {
                DB::table('member_assignments')->where('id', $assignment->id)->update([
                    'plan_name' => $plan->name,
                    'quota_bytes' => $plan->quota_gib === null ? null : (int) $plan->quota_gib * 1073741824,
                    'reset_mode' => $plan->reset_mode,
                ]);
            }
        }

        Schema::create('access_group_member_assignment', function (Blueprint $table): void {
            $table->foreignId('member_assignment_id')->constrained('member_assignments')->restrictOnDelete();
            $table->foreignId('access_group_id')->constrained('access_groups')->restrictOnDelete();
            $table->primary(['member_assignment_id', 'access_group_id']);
        });

        $rows = DB::table('member_assignments')
            ->join('access_group_plan', 'access_group_plan.plan_id', '=', 'member_assignments.plan_id')
            ->select('member_assignments.id as member_assignment_id', 'access_group_plan.access_group_id')
            ->get()
            ->map(fn ($row) => [
                'member_assignment_id' => $row->member_assignment_id,
                'access_group_id' => $row->access_group_id,
            ])
            ->all();

        foreach (array_chunk($rows, 250) as $chunk) {
            DB::table('access_group_member_assignment')->insert($chunk);
        }
    }
};
