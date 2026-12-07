<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class () extends Migration {
    public $withinTransaction = false;

    public function up(): void
    {
        Schema::create('certificates', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('source', 20);
            $table->json('domains');
            $table->text('certificate_pem')->nullable();
            $table->text('private_key_pem')->nullable();
            $table->text('cloudflare_token')->nullable();
            $table->string('cloudflare_zone_id', 32)->nullable();
            $table->text('acme_account_key')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamp('last_attempt_at')->nullable();
            $table->text('last_error')->nullable();
            $table->unsignedBigInteger('revision')->default(1);
            $table->timestamps();
        });

        Schema::create('certificate_operations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('certificate_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->string('action', 32);
            $table->json('values_before')->nullable();
            $table->json('values_after');
            $table->timestamp('created_at');
        });

        match (DB::getDriverName()) {
            'sqlite' => $this->rebuildSqlite(true),
            'pgsql' => $this->alterPostgres(true),
            default => throw new RuntimeException('证书管理迁移只支持 SQLite 和 PostgreSQL。'),
        };
    }

    public function down(): void
    {
        if (DB::table('nodes')->whereNotNull('certificate_id')->exists()) {
            throw new RuntimeException('证书仍被节点引用，不能回滚证书管理迁移。');
        }

        match (DB::getDriverName()) {
            'sqlite' => $this->rebuildSqlite(false),
            'pgsql' => $this->alterPostgres(false),
            default => throw new RuntimeException('证书管理迁移只支持 SQLite 和 PostgreSQL。'),
        };
        Schema::dropIfExists('certificate_operations');
        Schema::dropIfExists('certificates');
    }

    private function rebuildSqlite(bool $managed): void
    {
        $sequence = Schema::hasTable('sqlite_sequence')
            ? DB::table('sqlite_sequence')->where('name', 'nodes')->value('seq')
            : null;

        DB::statement('PRAGMA foreign_keys = OFF');
        try {
            DB::beginTransaction();
            DB::statement('DROP TABLE IF EXISTS "nodes_certificate_rebuild"');
            DB::statement($this->sqliteNodesTable($managed));

            $target = $this->nodeColumns($managed);
            $source = $this->nodeColumns(false);
            if ($managed) {
                $source[] = 'NULL AS "certificate_id"';
            }
            DB::statement(sprintf(
                'INSERT INTO "nodes_certificate_rebuild" (%s) SELECT %s FROM "nodes"',
                implode(', ', $target),
                implode(', ', $source),
            ));
            DB::statement('DROP TABLE "nodes"');
            DB::statement('ALTER TABLE "nodes_certificate_rebuild" RENAME TO "nodes"');
            $this->createSqliteIndexes($managed);

            $current = DB::table('sqlite_sequence')->where('name', 'nodes')->value('seq');
            $sequence = max((int) ($sequence ?? 0), (int) ($current ?? 0));
            DB::table('sqlite_sequence')->whereIn('name', ['nodes', 'nodes_certificate_rebuild'])->delete();
            if ($sequence > 0) {
                DB::table('sqlite_sequence')->insert(['name' => 'nodes', 'seq' => $sequence]);
            }
            DB::commit();
        } catch (Throwable $exception) {
            DB::rollBack();
            throw $exception;
        } finally {
            DB::statement('PRAGMA foreign_keys = ON');
        }

        if (DB::select('PRAGMA foreign_key_check') !== []) {
            throw new RuntimeException('证书迁移后的 SQLite 外键检查失败。');
        }
        $integrity = DB::selectOne('PRAGMA integrity_check');
        if (($integrity->integrity_check ?? null) !== 'ok') {
            throw new RuntimeException('证书迁移后的 SQLite 完整性检查失败。');
        }
    }

    private function alterPostgres(bool $managed): void
    {
        DB::transaction(function () use ($managed): void {
            if ($managed) {
                Schema::table('nodes', function (Blueprint $table): void {
                    $table->foreignId('certificate_id')->nullable()->constrained('certificates')->restrictOnDelete();
                    $table->index('certificate_id');
                });
            }
            DB::statement('ALTER TABLE "nodes" DROP CONSTRAINT "nodes_protocol_fields_check"');
            DB::statement('ALTER TABLE "nodes" ADD CONSTRAINT "nodes_protocol_fields_check" CHECK ('.$this->protocolFields($managed).')');
            if (! $managed) {
                Schema::table('nodes', function (Blueprint $table): void {
                    $table->dropForeign(['certificate_id']);
                    $table->dropColumn('certificate_id');
                });
            }
        });
    }

    private function protocolFields(bool $managed): string
    {
        $vlessCertificate = $managed ? ' AND "certificate_id" IS NULL' : '';
        $tlsMaterial = $managed
            ? ' AND (("certificate_id" IS NOT NULL AND "tls_certificate_path" IS NULL AND "tls_private_key_path" IS NULL) OR ("certificate_id" IS NULL AND "tls_certificate_path" IS NOT NULL AND "tls_private_key_path" IS NOT NULL))'
            : ' AND "tls_certificate_path" IS NOT NULL AND "tls_private_key_path" IS NOT NULL';

        return '(("protocol" = \'vless\''
            .' AND "handshake_address" IS NOT NULL AND "handshake_port" IS NOT NULL'
            .' AND "reality_private_key" IS NOT NULL AND "reality_public_key" IS NOT NULL AND "reality_short_id" IS NOT NULL'
            .' AND "tls_certificate_path" IS NULL AND "tls_private_key_path" IS NULL'.$vlessCertificate.')'
            .' OR ("protocol" IN (\'hysteria2\', \'anytls\', \'tuic\')'
            .' AND "handshake_address" IS NULL AND "handshake_port" IS NULL'
            .' AND "reality_private_key" IS NULL AND "reality_public_key" IS NULL AND "reality_short_id" IS NULL'
            .$tlsMaterial.'))';
    }

    private function nodeColumns(bool $managed): array
    {
        $columns = [
            'id', 'vps_id', 'name', 'protocol', 'port', 'connect_address', 'server_name',
            'handshake_address', 'handshake_port', 'reality_private_key', 'reality_public_key',
            'reality_short_id', 'tls_certificate_path', 'tls_private_key_path', 'sort_order',
            'is_active', 'api_key', 'api_key_hash', 'api_key_version', 'api_key_rotated_at',
            'last_seen_at', 'created_at', 'updated_at', 'traffic_multiplier', 'outbound_rules',
            'connect_port', 'warp_port', 'hysteria2_ports', 'hysteria2_obfs_password',
        ];
        if ($managed) {
            $columns[] = 'certificate_id';
        }

        return array_map(fn (string $column) => '"'.$column.'"', $columns);
    }

    private function createSqliteIndexes(bool $managed): void
    {
        DB::statement('CREATE UNIQUE INDEX "nodes_vps_transport_port_unique" ON "nodes" ("vps_id", "transport", "port")');
        DB::statement('CREATE UNIQUE INDEX "nodes_api_key_hash_unique" ON "nodes" ("api_key_hash")');
        DB::statement('CREATE INDEX "nodes_vps_sort_order_id_index" ON "nodes" ("vps_id", "sort_order", "id")');
        DB::statement('CREATE INDEX "nodes_sort_order_id_index" ON "nodes" ("sort_order", "id")');
        if ($managed) {
            DB::statement('CREATE INDEX "nodes_certificate_id_index" ON "nodes" ("certificate_id")');
        }
    }

    private function sqliteNodesTable(bool $managed): string
    {
        $certificateColumn = $managed ? '"certificate_id" integer null,' : '';
        $certificateForeign = $managed ? 'constraint "nodes_certificate_id_foreign" foreign key ("certificate_id") references "certificates" ("id") on delete restrict,' : '';
        $protocolFields = $this->protocolFields($managed);

        return <<<SQL
            CREATE TABLE "nodes_certificate_rebuild" (
                "id" integer primary key autoincrement not null,
                "vps_id" integer not null,
                {$certificateColumn}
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
                "traffic_multiplier" numeric not null default 1.00,
                "outbound_rules" text null,
                "connect_port" integer null,
                "warp_port" integer null,
                "hysteria2_ports" varchar(11) null,
                "hysteria2_obfs_password" text null,
                constraint "nodes_vps_id_foreign" foreign key ("vps_id") references "vps" ("id") on delete restrict,
                {$certificateForeign}
                constraint "nodes_protocol_check" check ("protocol" in ('vless', 'hysteria2', 'anytls', 'tuic')),
                constraint "nodes_port_check" check ("port" between 1 and 65535),
                constraint "nodes_handshake_port_check" check ("handshake_port" is null or "handshake_port" between 1 and 65535),
                constraint "nodes_sort_order_check" check ("sort_order" between 0 and 2147483647),
                constraint "nodes_api_key_version_check" check ("api_key_version" between 1 and 2147483647),
                constraint "nodes_traffic_multiplier_check" check ("traffic_multiplier" between 0 and 100),
                constraint "nodes_protocol_fields_check" check ({$protocolFields})
            )
            SQL;
    }
};
