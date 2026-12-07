<?php

namespace App\Console\Commands;

use App\Models\MemberAssignment;
use App\Models\MemberAssignmentOperation;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class PrepareNodeRebuild extends Command
{
    protected $signature = 'nodes:prepare-rebuild
        {--apply : Clear the old node subsystem and reset current assignment counters}
        {--actor= : Administrator user ID recorded on usage_reset operations}';

    protected $description = 'Inventory or explicitly clear the legacy node subsystem before the N1 migration';

    private const array TABLES = ['nodes', 'node_operations', 'access_group_node', 'node_traffic_grants', 'node_traffic_batches', 'traffic_daily_usages'];

    public function handle(): int
    {
        if (Schema::hasTable('vps') || Schema::hasColumn('nodes', 'protocol')) {
            $this->components->error('N1 schema already applied; this command only prepares the legacy node subsystem.');

            return self::FAILURE;
        }

        if (! $this->option('apply')) {
            $this->renderInventory($this->inventory());

            return self::SUCCESS;
        }

        $actor = User::query()->where('is_admin', true)->find((int) $this->option('actor'));
        if (! $actor) {
            $this->components->error('--actor must reference an existing administrator.');

            return self::FAILURE;
        }

        try {
            $summary = DB::transaction(function () use ($actor): array {
                // Serialize with node/assignment writers before taking the snapshot.
                if (Schema::hasTable('nodes')) {
                    DB::table('nodes')->update(['id' => DB::raw('id')]);
                }
                $inventory = $this->inventory();
                $reset = 0;
                $resetBytes = 0;
                MemberAssignment::query()
                    ->where(fn ($query) => $query->where('upload_bytes', '<>', 0)->orWhere('download_bytes', '<>', 0))
                    ->eachById(function (MemberAssignment $assignment) use ($actor, &$reset, &$resetBytes): void {
                        $before = $assignment->only(['user_id', 'plan_id', 'plan_name', 'quota_bytes', 'reset_mode', 'upload_bytes', 'download_bytes', 'assigned_at', 'expires_at', 'revoked_at', 'next_reset_at', 'last_reset_period']);
                        $resetBytes += $before['upload_bytes'] + $before['download_bytes'];
                        $assignment->forceFill(['upload_bytes' => 0, 'download_bytes' => 0])->save();
                        MemberAssignmentOperation::create([
                            'assignment_id' => $assignment->id,
                            'actor_id' => $actor->id,
                            'action' => 'usage_reset',
                            'values_before' => $before,
                            'values_after' => $assignment->only(['user_id', 'plan_id', 'plan_name', 'quota_bytes', 'reset_mode', 'upload_bytes', 'download_bytes', 'assigned_at', 'expires_at', 'revoked_at', 'next_reset_at', 'last_reset_period']),
                        ]);
                        $reset++;
                    });

                // Children first: node FKs are RESTRICT, and node ID sequences are
                // deliberately left intact so deleted identities are never reused.
                foreach (['node_traffic_batches', 'traffic_daily_usages', 'node_traffic_grants', 'node_operations', 'access_group_node', 'nodes'] as $table) {
                    if (Schema::hasTable($table)) {
                        DB::table($table)->delete();
                    }
                }

                return ['inventory' => $inventory, 'reset_assignments' => $reset, 'reset_bytes' => $resetBytes];
            }, 5);
        } catch (RuntimeException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->renderInventory($summary['inventory']);
        $this->newLine();
        $this->components->info(sprintf(
            'Cleared the legacy node subsystem; reset %d assignment(s) totaling %s bytes and wrote usage_reset audits. Run `php artisan migrate` next.',
            $summary['reset_assignments'],
            number_format($summary['reset_bytes']),
        ));

        return self::SUCCESS;
    }

    private function inventory(): array
    {
        $tables = [];
        foreach (self::TABLES as $table) {
            $tables[$table] = Schema::hasTable($table) ? DB::table($table)->count() : 0;
        }
        $assignments = Schema::hasTable('member_assignments') ? DB::table('member_assignments')
            ->where(fn ($query) => $query->where('upload_bytes', '<>', 0)->orWhere('download_bytes', '<>', 0)) : null;

        return [
            'tables' => $tables,
            'nonzero_assignments' => $assignments?->count() ?? 0,
            'nonzero_bytes' => (int) (($assignments?->sum('upload_bytes') ?? 0) + ($assignments?->sum('download_bytes') ?? 0)),
            'node_id_high_water' => $this->nodeHighWater(),
        ];
    }

    private function nodeHighWater(): ?int
    {
        if (! Schema::hasTable('nodes')) {
            return null;
        }
        if (DB::getDriverName() === 'sqlite') {
            return DB::table('sqlite_sequence')->where('name', 'nodes')->value('seq');
        }

        return DB::table('nodes')->max('id');
    }

    private function renderInventory(array $inventory): void
    {
        $this->components->info('Legacy node subsystem inventory (read-only unless --apply is given).');
        $this->table(['Table', 'Rows'], collect($inventory['tables'])->map(fn ($rows, $table) => [$table, $rows])->values()->all());
        $this->line(sprintf('Assignments with non-zero counters: %d (%s bytes)', $inventory['nonzero_assignments'], number_format($inventory['nonzero_bytes'])));
        $this->line(sprintf('Node ID high-water mark: %s', $inventory['node_id_high_water'] ?? 'none'));
        $this->line('Preserved: accounts, plans, access groups, credentials, subscription tokens, announcements, Telegram data, allocations and reset anchors.');
    }
}
