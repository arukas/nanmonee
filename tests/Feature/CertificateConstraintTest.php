<?php

namespace Tests\Feature;

use App\Models\Certificate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\AssertsDatabaseRestrictions;
use Tests\TestCase;

class CertificateConstraintTest extends TestCase
{
    use AssertsDatabaseRestrictions;
    use RefreshDatabase;

    public function test_tls_nodes_accept_managed_certificates_and_legacy_file_paths(): void
    {
        $certificate = $this->certificate();

        $vps = $this->makeVps();
        $managed = $this->makeNode([
            'protocol' => 'hysteria2',
            'certificate_id' => $certificate->id,
            'tls_certificate_path' => null,
            'tls_private_key_path' => null,
        ], $vps);
        $legacy = $this->makeNode(['protocol' => 'anytls'], $vps);

        $this->assertSame($certificate->id, $managed->certificate_id);
        $this->assertNull($legacy->certificate_id);
        $this->assertSame($certificate->id, $managed->certificate->id);
    }

    public function test_database_rejects_missing_or_mixed_tls_material_and_vless_certificates(): void
    {
        $certificate = $this->certificate();

        foreach ([
            ['hysteria2', $certificate->id, '/etc/fullchain.pem', '/etc/privkey.pem'],
            ['hysteria2', null, null, null],
            ['vless', $certificate->id, null, null],
        ] as [$protocol, $certificateId, $certificatePath, $keyPath]) {
            $exception = $this->assertDatabaseRestricts(fn () => $this->makeNode([
                'protocol' => $protocol,
                'certificate_id' => $certificateId,
                'tls_certificate_path' => $certificatePath,
                'tls_private_key_path' => $keyPath,
            ]));
            $this->assertCheckViolation($exception);
        }

        $this->assertDatabaseCount('nodes', 0);
    }

    public function test_referenced_certificates_cannot_be_deleted_and_rollback_keeps_managed_nodes(): void
    {
        $certificate = $this->certificate();
        $this->makeNode([
            'protocol' => 'tuic',
            'certificate_id' => $certificate->id,
            'tls_certificate_path' => null,
            'tls_private_key_path' => null,
        ]);

        $exception = $this->assertDatabaseRestricts(fn () => $certificate->delete());
        $this->assertForeignKeyRestriction($exception);

        $migration = require database_path('migrations/2026_12_01_000001_create_certificates.php');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('仍被节点引用');
        $migration->down();
    }

    public function test_rebuilding_nodes_preserves_the_deleted_id_high_water_mark(): void
    {
        $vps = $this->makeVps();
        $migration = require database_path('migrations/2026_12_01_000001_create_certificates.php');
        $migration->down();

        $node = $this->makeNode(['id' => 42], $vps);
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("SELECT setval(pg_get_serial_sequence('nodes', 'id'), 42)");
        }
        $node->delete();

        $migration->up();
        $this->assertSame(43, $this->makeNode([], $vps)->id);
    }

    public function test_key_algorithm_migration_backfills_managed_sources_to_p384_and_leaves_uploads_null(): void
    {
        $migration = require database_path('migrations/2026_12_06_000001_add_key_algorithm_to_certificates.php');
        $migration->down();

        $uploadId = DB::table('certificates')->insertGetId([
            'name' => '上传',
            'source' => 'upload',
            'domains' => json_encode(['upload.example.com']),
            'status' => 'active',
            'revision' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $dnsId = DB::table('certificates')->insertGetId([
            'name' => 'DNS',
            'source' => 'dns_01',
            'domains' => json_encode(['dns.example.com']),
            'status' => 'active',
            'revision' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $selfId = DB::table('certificates')->insertGetId([
            'name' => '自签',
            'source' => 'self_signed',
            'domains' => json_encode(['self.example.com']),
            'status' => 'active',
            'revision' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration->up();

        $this->assertNull(DB::table('certificates')->where('id', $uploadId)->value('key_algorithm'));
        $this->assertSame('ecdsa_p384', DB::table('certificates')->where('id', $dnsId)->value('key_algorithm'));
        $this->assertSame('ecdsa_p384', DB::table('certificates')->where('id', $selfId)->value('key_algorithm'));
    }

    private function certificate(): Certificate
    {
        return Certificate::forceCreate([
            'name' => '数据库证书',
            'source' => 'upload',
            'domains' => ['node.example.com'],
            'certificate_pem' => 'certificate',
            'private_key_pem' => 'private',
            'status' => 'active',
            'issued_at' => now(),
            'expires_at' => now()->addDays(60),
            'revision' => 1,
        ]);
    }
}
