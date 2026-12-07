<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class () extends Migration {
    public function up(): void
    {
        DB::transaction(function (): void {
            foreach (['nodes', 'node_traffic_batches'] as $table) {
                DB::statement("ALTER TABLE $table ADD COLUMN traffic_multiplier DECIMAL(5, 2) NOT NULL DEFAULT 1.00 CHECK (traffic_multiplier BETWEEN 0 AND 100)");
            }
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            foreach (['node_traffic_batches', 'nodes'] as $table) {
                DB::statement("ALTER TABLE $table DROP COLUMN traffic_multiplier");
            }
        });
    }
};
