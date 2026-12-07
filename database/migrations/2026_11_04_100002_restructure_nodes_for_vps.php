<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Restructures `nodes` into the VPS-owned model. The node subsystem must be
 * empty (see `nodes:prepare-rebuild`); this migration never converts old rows,
 * never fills a default VPS, and refuses to run before the explicit reset.
 */
return new class () extends Migration {
    // SQLite needs `PRAGMA foreign_keys` outside a transaction; PostgreSQL is
    // wrapped explicitly below instead of relying on Laravel's automatic one.
    public $withinTransaction = false;

    public function up(): void
    {
        $this->assertRebuildPrerequisites();

        match (DB::getDriverName()) {
            'sqlite' => $this->rebuildSqlite(),
            'pgsql' => $this->alterPostgres(),
            default => throw new \RuntimeException('The N1 node restructure only supports SQLite and PostgreSQL.'),
        };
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
                'N1 requires an empty node subsystem: populated tables [%s], member assignments with traffic [%d].',
                implode(', ', $populated),
                $counters,
            ));
        }
    }

    private function rebuildSqlite(): void
    {
        $sequence = Schema::hasTable('sqlite_sequence')
            ? DB::table('sqlite_sequence')->where('name', 'nodes')->value('seq')
            : null;

        DB::statement('PRAGMA foreign_keys = OFF');
        try {
            DB::beginTransaction();
            DB::statement('DROP TABLE IF EXISTS "nodes_n1_rebuild"');
            DB::statement($this->sqliteNodesTable());
            DB::statement('DROP TABLE "nodes"');
            DB::statement('ALTER TABLE "nodes_n1_rebuild" RENAME TO "nodes"');
            DB::statement('CREATE UNIQUE INDEX "nodes_vps_transport_port_unique" ON "nodes" ("vps_id", "transport", "port")');
            DB::statement('CREATE UNIQUE INDEX "nodes_api_key_hash_unique" ON "nodes" ("api_key_hash")');
            DB::statement('CREATE INDEX "nodes_vps_sort_order_id_index" ON "nodes" ("vps_id", "sort_order", "id")');
            DB::statement('CREATE INDEX "nodes_sort_order_id_index" ON "nodes" ("sort_order", "id")');

            // Preserve the SQLite AUTOINCREMENT high-water mark so instance
            // paths and IDs from deleted nodes are never reused.
            DB::table('sqlite_sequence')->whereIn('name', ['nodes', 'nodes_n1_rebuild'])->delete();
            if ($sequence !== null) {
                DB::table('sqlite_sequence')->insert(['name' => 'nodes', 'seq' => $sequence]);
            }
            DB::commit();
        } catch (Throwable $exception) {
            DB::rollBack();
            throw $exception;
        } finally {
            DB::statement('PRAGMA foreign_keys = ON');
        }

        $violations = DB::select('PRAGMA foreign_key_check');
        if ($violations !== []) {
            throw new \RuntimeException('SQLite foreign key check failed after the N1 node restructure.');
        }
        $integrity = DB::selectOne('PRAGMA integrity_check');
        if (($integrity->integrity_check ?? null) !== 'ok') {
            throw new \RuntimeException('SQLite integrity check failed after the N1 node restructure.');
        }
    }

    private function sqliteNodesTable(): string
    {
        return <<<'SQL'
            CREATE TABLE "nodes_n1_rebuild" (
                "id" integer primary key autoincrement not null,
                "vps_id" integer not null,
                "name" varchar not null,
                "protocol" varchar not null,
                "transport" varchar(3) generated always as (case when "protocol" in ('vless', 'anytls') then 'tcp' else 'udp' end) stored,
                "port" integer not null,
                "connect_address" varchar null,
                "server_name" varchar not null,
                "handshake_address" varchar null,
                "handshake_port" integer null,
                "reality_private_key" text null,
                "reality_public_key" varchar null,
                "reality_short_id" text null,
                "tls_certificate_path" varchar null,
                "tls_private_key_path" varchar null,
                "sort_order" integer not null default 0,
                "is_active" tinyint(1) not null default 0,
                "api_key" text not null,
                "api_key_hash" varchar(64) not null,
                "api_key_version" integer not null default 1,
                "api_key_rotated_at" datetime not null,
                "last_seen_at" datetime null,
                "created_at" datetime null,
                "updated_at" datetime null,
                constraint "nodes_vps_id_foreign" foreign key ("vps_id") references "vps" ("id") on delete restrict,
                constraint "nodes_protocol_check" check ("protocol" in ('vless', 'hysteria2', 'anytls', 'tuic')),
                constraint "nodes_port_check" check ("port" between 1 and 65535),
                constraint "nodes_handshake_port_check" check ("handshake_port" is null or "handshake_port" between 1 and 65535),
                constraint "nodes_sort_order_check" check ("sort_order" between 0 and 2147483647),
                constraint "nodes_api_key_version_check" check ("api_key_version" between 1 and 2147483647),
                constraint "nodes_protocol_fields_check" check (
                    (
                        "protocol" = 'vless'
                        and "handshake_address" is not null
                        and "handshake_port" is not null
                        and "reality_private_key" is not null
                        and "reality_public_key" is not null
                        and "reality_short_id" is not null
                        and "tls_certificate_path" is null
                        and "tls_private_key_path" is null
                    ) or (
                        "protocol" in ('hysteria2', 'anytls', 'tuic')
                        and "handshake_address" is null
                        and "handshake_port" is null
                        and "reality_private_key" is null
                        and "reality_public_key" is null
                        and "reality_short_id" is null
                        and "tls_certificate_path" is not null
                        and "tls_private_key_path" is not null
                    )
                )
            )
            SQL;
    }

    private function alterPostgres(): void
    {
        DB::transaction(function (): void {
            DB::statement('ALTER TABLE "nodes" DROP COLUMN "profile"');
            DB::statement('ALTER TABLE "nodes" DROP COLUMN "server_address"');
            DB::statement('ALTER TABLE "nodes" ADD COLUMN "vps_id" bigint NOT NULL');
            DB::statement('ALTER TABLE "nodes" ADD COLUMN "protocol" varchar(16) NOT NULL');
            DB::statement('ALTER TABLE "nodes" ALTER COLUMN "port" TYPE integer');
            DB::statement('ALTER TABLE "nodes" ALTER COLUMN "handshake_port" TYPE integer');
            DB::statement('ALTER TABLE "nodes" ADD COLUMN "connect_address" varchar(253) NULL');
            DB::statement('ALTER TABLE "nodes" ALTER COLUMN "api_key" SET NOT NULL');
            DB::statement('ALTER TABLE "nodes" ALTER COLUMN "api_key_hash" SET NOT NULL');
            DB::statement('ALTER TABLE "nodes" ALTER COLUMN "api_key_version" TYPE integer');
            DB::statement('ALTER TABLE "nodes" ALTER COLUMN "api_key_version" SET DEFAULT 1');
            DB::statement('ALTER TABLE "nodes" ALTER COLUMN "api_key_version" SET NOT NULL');
            DB::statement('ALTER TABLE "nodes" ALTER COLUMN "api_key_rotated_at" SET NOT NULL');
            DB::statement(<<<'SQL'
                ALTER TABLE "nodes" ADD COLUMN "transport" varchar(3)
                GENERATED ALWAYS AS (CASE WHEN "protocol" IN ('vless', 'anytls') THEN 'tcp' ELSE 'udp' END) STORED
                SQL);

            DB::statement('ALTER TABLE "nodes" ADD CONSTRAINT "nodes_vps_id_foreign" FOREIGN KEY ("vps_id") REFERENCES "vps" ("id") ON DELETE RESTRICT');
            DB::statement('ALTER TABLE "nodes" ADD CONSTRAINT "nodes_protocol_check" CHECK ("protocol" IN (\'vless\', \'hysteria2\', \'anytls\', \'tuic\'))');
            DB::statement('ALTER TABLE "nodes" ADD CONSTRAINT "nodes_port_check" CHECK ("port" BETWEEN 1 AND 65535)');
            DB::statement('ALTER TABLE "nodes" ADD CONSTRAINT "nodes_handshake_port_check" CHECK ("handshake_port" IS NULL OR "handshake_port" BETWEEN 1 AND 65535)');
            DB::statement('ALTER TABLE "nodes" ADD CONSTRAINT "nodes_sort_order_check" CHECK ("sort_order" BETWEEN 0 AND 2147483647)');
            DB::statement('ALTER TABLE "nodes" ADD CONSTRAINT "nodes_api_key_version_check" CHECK ("api_key_version" BETWEEN 1 AND 2147483647)');
            DB::statement(<<<'SQL'
                ALTER TABLE "nodes" ADD CONSTRAINT "nodes_protocol_fields_check" CHECK (
                    (
                        "protocol" = 'vless'
                        AND "handshake_address" IS NOT NULL
                        AND "handshake_port" IS NOT NULL
                        AND "reality_private_key" IS NOT NULL
                        AND "reality_public_key" IS NOT NULL
                        AND "reality_short_id" IS NOT NULL
                        AND "tls_certificate_path" IS NULL
                        AND "tls_private_key_path" IS NULL
                    ) OR (
                        "protocol" IN ('hysteria2', 'anytls', 'tuic')
                        AND "handshake_address" IS NULL
                        AND "handshake_port" IS NULL
                        AND "reality_private_key" IS NULL
                        AND "reality_public_key" IS NULL
                        AND "reality_short_id" IS NULL
                        AND "tls_certificate_path" IS NOT NULL
                        AND "tls_private_key_path" IS NOT NULL
                    )
                )
                SQL);

            DB::statement('CREATE UNIQUE INDEX "nodes_vps_transport_port_unique" ON "nodes" ("vps_id", "transport", "port")');
            DB::statement('CREATE INDEX "nodes_vps_sort_order_id_index" ON "nodes" ("vps_id", "sort_order", "id")');
        });
    }
};
