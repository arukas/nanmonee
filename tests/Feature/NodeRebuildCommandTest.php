<?php

namespace Tests\Feature;

use App\Models\AccessGroup;
use App\Models\MemberAssignment;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class NodeRebuildCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $database;
    private string $default;

    protected function setUp(): void
    {
        parent::setUp();
        // The command under test runs against its own legacy SQLite file, so
        // the connection is switched for the duration of the test. Remember
        // what the suite was configured with: restoring the literal 'sqlite'
        // would try to open the PostgreSQL database name as a SQLite path.
        $this->default = config('database.default');
        $this->database = tempnam(sys_get_temp_dir(), 'nanmonee-rebuild-');
        config(['database.connections.rebuild' => ['driver' => 'sqlite', 'database' => $this->database, 'prefix' => '', 'foreign_key_constraints' => true]]);
        DB::purge('rebuild');
        config(['database.default' => 'rebuild']);
        $paths = array_values(array_filter(glob(database_path('migrations/*.php')), fn (string $path) => basename($path) < '2026_11_04_100001'));
        Artisan::call('migrate', ['--database' => 'rebuild', '--force' => true, '--path' => $paths, '--realpath' => true]);
    }

    protected function tearDown(): void
    {
        DB::disconnect('rebuild');
        config(['database.default' => $this->default]);
        foreach (glob($this->database.'*') as $path) {
            unlink($path);
        }
        parent::tearDown();
    }

    public function test_the_command_inventories_and_explicitly_clears_the_legacy_subsystem_before_the_destructive_migration(): void
    {
        $admin = User::factory()->admin()->create();
        $plan = Plan::create(['name' => '保留套餐', 'quota_gib' => 10, 'reset_mode' => 'never', 'is_active' => true]);
        $group = AccessGroup::create(['name' => '保留访问组', 'is_active' => true]);
        $member = User::factory()->create();
        $assignment = MemberAssignment::forceCreate([
            'user_id' => $member->id, 'plan_id' => $plan->id, 'plan_name' => $plan->name, 'quota_bytes' => 1024,
            'upload_bytes' => 13, 'download_bytes' => 27, 'reset_mode' => 'never', 'assigned_at' => now(),
        ]);
        DB::table('access_group_member_assignment')->insert(['member_assignment_id' => $assignment->id, 'access_group_id' => $group->id]);
        DB::table('nodes')->insert([
            'id' => 42, 'name' => '旧节点', 'profile' => 'xboard_node_113_singbox', 'server_address' => 'old.example.com',
            'port' => 443, 'server_name' => 'www.apple.com', 'handshake_address' => 'www.apple.com', 'handshake_port' => 443,
            'reality_private_key' => 'private', 'reality_public_key' => 'public', 'reality_short_id' => 'short',
            'sort_order' => 0, 'is_active' => true, 'api_key' => 'key', 'api_key_hash' => hash('sha256', 'key'),
            'api_key_version' => 1, 'api_key_rotated_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('access_group_node')->insert(['node_id' => 42, 'access_group_id' => $group->id]);
        DB::table('node_operations')->insert(['node_id' => 42, 'actor_id' => $admin->id, 'action' => 'created', 'values_after' => '{}', 'created_at' => now()]);
        DB::table('node_traffic_grants')->insert(['node_id' => 42, 'user_id' => $member->id, 'first_issued_at' => now()]);
        DB::table('node_traffic_batches')->insert(['node_id' => 42, 'batch_id' => 'batch-1', 'payload_hash' => str_repeat('a', 64), 'sampled_from' => 1, 'sampled_to' => 2, 'received_at' => now(), 'usage_date' => '2026-11-01', 'business_timezone' => 'Asia/Shanghai', 'entries' => '[]']);
        DB::table('traffic_daily_usages')->insert(['node_id' => 42, 'user_id' => $member->id, 'usage_date' => '2026-11-01', 'upload_bytes' => 1, 'download_bytes' => 2]);

        $this->artisan('nodes:prepare-rebuild')->expectsOutputToContain('read-only unless --apply is given')->assertSuccessful();
        $this->assertDatabaseCount('nodes', 1);
        $this->assertSame(40, $assignment->fresh()->upload_bytes + $assignment->fresh()->download_bytes);

        $this->artisan('nodes:prepare-rebuild', ['--apply' => true, '--actor' => $admin->id])
            ->expectsOutputToContain('Run `php artisan migrate` next')->assertSuccessful();

        foreach (['nodes', 'node_operations', 'access_group_node', 'node_traffic_grants', 'node_traffic_batches', 'traffic_daily_usages'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertSame(0, $assignment->fresh()->upload_bytes);
        $this->assertSame(0, $assignment->fresh()->download_bytes);
        $this->assertDatabaseCount('plans', 1);
        $this->assertDatabaseCount('access_groups', 1);
        $this->assertDatabaseCount('member_assignments', 1);
        $audit = DB::table('member_assignment_operations')->where('action', 'usage_reset')->sole();
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertEquals(13, json_decode($audit->values_before, true)['upload_bytes']);
        $this->assertEquals(0, json_decode($audit->values_after, true)['upload_bytes']);

        // A second apply is idempotent and writes no extra audit.
        $this->artisan('nodes:prepare-rebuild', ['--apply' => true, '--actor' => $admin->id])->assertSuccessful();
        $this->assertDatabaseCount('member_assignment_operations', 1);
        $this->assertSame(42, (int) DB::table('sqlite_sequence')->where('name', 'nodes')->value('seq'));

        // The destructive migrations then run on the emptied legacy schema.
        $first = require database_path('migrations/2026_11_04_100001_create_vps_and_operations.php');
        $first->up();
        $second = require database_path('migrations/2026_11_04_100002_restructure_nodes_for_vps.php');
        $second->up();
        $this->assertTrue(Schema::hasTable('vps'));
        $this->assertTrue(Schema::hasColumns('nodes', ['vps_id', 'protocol', 'transport']));
        $this->assertDatabaseCount('nodes', 0);
    }

    public function test_the_destructive_migration_refuses_populated_legacy_tables(): void
    {
        $this->legacyNode(7);
        $migration = require database_path('migrations/2026_11_04_100001_create_vps_and_operations.php');

        try {
            $migration->up();
            $this->fail('The migration must refuse a populated node subsystem.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('nodes:prepare-rebuild', $exception->getMessage());
        }
        $this->assertFalse(Schema::hasTable('vps'));
    }

    public function test_rebuild_resets_and_audits_assignments_across_chunk_boundaries(): void
    {
        $admin = User::factory()->admin()->create();
        $members = User::factory()->count(1001)->create();
        $plan = Plan::create(['name' => '保留套餐', 'quota_gib' => 10, 'reset_mode' => 'never', 'is_active' => true]);
        DB::table('member_assignments')->insert($members->map(fn (User $member) => [
            'user_id' => $member->id, 'plan_id' => $plan->id, 'plan_name' => $plan->name, 'quota_bytes' => 1024,
            'upload_bytes' => 1, 'download_bytes' => 2, 'reset_mode' => 'never', 'assigned_at' => now(),
        ])->all());
        $this->legacyNode(7);

        $this->artisan('nodes:prepare-rebuild', ['--apply' => true, '--actor' => $admin->id])
            ->expectsOutputToContain('reset 1001 assignment(s)')->assertSuccessful();

        $this->assertSame(0, MemberAssignment::where('upload_bytes', '<>', 0)->orWhere('download_bytes', '<>', 0)->count());
        $this->assertDatabaseCount('member_assignment_operations', 1001);
        $this->assertDatabaseCount('member_assignments', 1001);
        $this->assertDatabaseHas('member_assignment_operations', ['assignment_id' => MemberAssignment::max('id'), 'action' => 'usage_reset', 'actor_id' => $admin->id]);
        $first = require database_path('migrations/2026_11_04_100001_create_vps_and_operations.php');
        $first->up();
        $second = require database_path('migrations/2026_11_04_100002_restructure_nodes_for_vps.php');
        $second->up();
        $this->assertTrue(Schema::hasColumns('nodes', ['vps_id', 'protocol']));
    }

    public function test_the_command_refuses_to_run_after_the_n1_schema_is_applied(): void
    {
        $first = require database_path('migrations/2026_11_04_100001_create_vps_and_operations.php');
        $first->up();
        $second = require database_path('migrations/2026_11_04_100002_restructure_nodes_for_vps.php');
        $second->up();

        $this->artisan('nodes:prepare-rebuild')
            ->expectsOutputToContain('N1 schema already applied')->assertFailed();
    }

    private function legacyNode(int $id): void
    {
        DB::table('nodes')->insert([
            'id' => $id, 'name' => '旧节点', 'profile' => 'xboard_node_113_singbox', 'server_address' => 'old.example.com',
            'port' => 443, 'server_name' => 'www.apple.com', 'handshake_address' => 'www.apple.com', 'handshake_port' => 443,
            'reality_private_key' => 'private', 'reality_public_key' => 'public', 'reality_short_id' => 'short',
            'sort_order' => 0, 'is_active' => true, 'api_key' => 'key', 'api_key_hash' => hash('sha256', 'key'),
            'api_key_version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
