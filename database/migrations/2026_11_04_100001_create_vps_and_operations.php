<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    /**
     * The node subsystem must be emptied through `nodes:prepare-rebuild` before
     * this destructive structure change. This check runs before any DDL so a
     * normal `migrate` on a populated database never leaves half the new schema.
     */
    public function up(): void
    {
        $this->assertRebuildPrerequisites();

        Schema::create('vps', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('public_address', 253)->unique('vps_public_address_unique');
            $table->string('notes', 1000)->nullable();
            $table->timestamps();
        });

        Schema::create('vps_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vps_id')->constrained('vps')->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 16);
            $table->json('values_before')->nullable();
            $table->json('values_after');
            $table->timestamp('created_at');
            $table->index(['vps_id', 'created_at', 'id']);
        });
    }

    public function down(): void
    {
        throw new \RuntimeException('The N1 schema is destructive; restore the complete backup group instead of rolling it back.');
    }

    private function assertRebuildPrerequisites(): void
    {
        $tables = ['nodes', 'node_operations', 'access_group_node', 'node_traffic_grants', 'node_traffic_batches', 'traffic_daily_usages'];
        $populated = [];
        foreach ($tables as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                $populated[] = $table;
            }
        }

        $counters = Schema::hasTable('member_assignments')
            ? DB::table('member_assignments')->where('upload_bytes', '<>', 0)->orWhere('download_bytes', '<>', 0)->count()
            : 0;

        if ($populated !== [] || $counters > 0) {
            throw new \RuntimeException(sprintf(
                'N1 requires an empty node subsystem: populated tables [%s], member assignments with traffic [%d]. Run `php artisan nodes:prepare-rebuild --apply --actor=<admin-id>` after taking a backup.',
                implode(', ', $populated),
                $counters,
            ));
        }
    }
};
