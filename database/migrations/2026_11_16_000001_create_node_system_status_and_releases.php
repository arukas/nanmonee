<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public function up(): void
    {
        // One row per node: the newest sysinfo sample the agent reported. The
        // history stays in the agent's journal; the panel only needs the latest
        // state to render the host and spot a stale or unhealthy machine.
        Schema::create('node_system_statuses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('node_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('report_protocol', 32);
            $table->string('agent_version', 32);
            $table->string('kernel_version', 32)->nullable();
            $table->string('kernel_commit', 40)->nullable();

            $table->string('hostname', 253)->nullable();
            $table->string('os', 128)->nullable();
            $table->string('kernel', 64)->nullable();
            $table->string('arch', 32)->nullable();
            $table->string('virtualization', 32)->nullable();
            $table->string('cpu_model', 128)->nullable();
            $table->unsignedSmallInteger('cpu_cores')->default(0);
            $table->unsignedSmallInteger('cpu_physical_cores')->default(0);
            $table->unsignedInteger('cpu_mhz')->default(0);
            $table->bigInteger('memory_total_bytes')->default(0);
            $table->bigInteger('swap_total_bytes')->default(0);
            $table->bigInteger('boot_time')->default(0);
            $table->bigInteger('uptime_seconds')->default(0);

            // Percentages keep two decimals; the agent only measures one.
            $table->decimal('cpu_percent', 5, 2)->default(0);
            $table->decimal('load_one', 8, 2)->default(0);
            $table->decimal('load_five', 8, 2)->default(0);
            $table->decimal('load_fifteen', 8, 2)->default(0);
            $table->bigInteger('memory_used_bytes')->default(0);
            $table->bigInteger('memory_available_bytes')->default(0);
            $table->bigInteger('swap_used_bytes')->default(0);
            // Real mounts only, largest first, bounded by the API to eight.
            $table->json('disks')->nullable();
            $table->string('disk_error', 120)->nullable();
            $table->bigInteger('process_rss_bytes')->default(0);
            $table->unsignedSmallInteger('process_threads')->default(0);
            $table->unsignedSmallInteger('process_goroutines')->default(0);

            // sampled_at is the agent clock, reported_at the panel clock. Only a
            // newer sample may overwrite the stored one.
            $table->timestamp('sampled_at');
            $table->timestamp('reported_at');
            $table->timestamps();

            $table->index('reported_at');
        });

        // A fixed binary version an operator has signed off for deployment. The
        // panel never builds a release; it records the digest the updater must
        // see before it replaces anything on a host.
        Schema::create('node_releases', function (Blueprint $table): void {
            $table->id();
            $table->string('version', 32)->unique();
            // Directory holding nanmonee-node, nanmonee-node-updater and
            // nanmonee-nodectl, without a trailing slash. Must be https.
            $table->string('download_base', 255);
            $table->string('node_sha256', 64);
            $table->string('updater_sha256', 64);
            $table->string('nodectl_sha256', 64);
            $table->string('notes', 500)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('vps', function (Blueprint $table): void {
            // The release every node on this VPS should run. One binary is shared
            // by all instances, so the target is per host, not per node.
            $table->foreignId('node_release_id')->nullable()->after('notes')
                ->constrained('node_releases')->nullOnDelete();
            $table->uuid('upgrade_request_id')->nullable()->after('node_release_id');
            $table->timestamp('upgrade_requested_at')->nullable();
            $table->foreignId('upgrade_requested_by')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->timestamp('upgrade_completed_at')->nullable();
            $table->string('upgrade_outcome', 16)->nullable();
            $table->string('upgrade_error', 500)->nullable();

            // The root updater authenticates with its own token, separate from
            // every node API key, so a compromised node cannot trigger an
            // upgrade and a compromised updater cannot speak as a node.
            $table->string('updater_token_hash', 64)->nullable();
            $table->timestamp('updater_token_issued_at')->nullable();
            $table->timestamp('updater_last_seen_at')->nullable();
            $table->string('updater_version', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('vps', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('upgrade_requested_by');
            $table->dropConstrainedForeignId('node_release_id');
            $table->dropColumn([
                'upgrade_request_id', 'upgrade_requested_at', 'upgrade_completed_at',
                'upgrade_outcome', 'upgrade_error', 'updater_token_hash',
                'updater_token_issued_at', 'updater_last_seen_at', 'updater_version',
            ]);
        });
        Schema::dropIfExists('node_releases');
        Schema::dropIfExists('node_system_statuses');
    }
};
