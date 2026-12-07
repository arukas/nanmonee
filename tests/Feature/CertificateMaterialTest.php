<?php

namespace Tests\Feature;

use App\Enums\CertificateKeyAlgorithm;
use App\Enums\CertificateSource;
use App\Models\Certificate;
use App\Services\Certificates\CertificateMaterial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\CertificateFixtures;
use Tests\TestCase;

class CertificateMaterialTest extends TestCase
{
    use CertificateFixtures;
    use RefreshDatabase;

    public function test_uploaded_certificate_uses_its_real_san_and_expiry_and_protects_secrets(): void
    {
        $fixture = $this->x509Material(['node.example.com', '*.example.net']);
        $material = app(CertificateMaterial::class)->parseUploaded($fixture['certificate_pem'], $fixture['private_key_pem']);

        $this->assertSame(['node.example.com', '*.example.net'], $material['domains']);
        $this->assertSame($fixture['certificate_pem'], $material['certificate_pem']);
        $this->assertSame($fixture['private_key_pem'], $material['private_key_pem']);
        $this->assertGreaterThan(now(), $material['expires_at']);

        $certificate = Certificate::forceCreate([
            'name' => '上传证书',
            'source' => CertificateSource::Upload,
            'status' => 'active',
            'cloudflare_token' => 'cf-secret',
            'acme_account_key' => 'account-secret',
            ...$material,
        ]);

        $raw = DB::table('certificates')->where('id', $certificate->id)->first();
        $this->assertNotSame($fixture['private_key_pem'], $raw->private_key_pem);
        $this->assertNotSame('cf-secret', $raw->cloudflare_token);
        $this->assertNotSame('account-secret', $raw->acme_account_key);
        $this->assertSame($fixture['private_key_pem'], $certificate->fresh()->private_key_pem);
        $this->assertArrayNotHasKey('private_key_pem', $certificate->toArray());
        $this->assertArrayNotHasKey('cloudflare_token', $certificate->toArray());
        $this->assertArrayNotHasKey('acme_account_key', $certificate->toArray());
    }

    public function test_non_self_signed_upload_requires_the_complete_chain(): void
    {
        $fixture = $this->x509ChainMaterial();
        $material = app(CertificateMaterial::class)->parseUploaded($fixture['certificate_pem'], $fixture['private_key_pem']);
        $this->assertSame(['node.example.com'], $material['domains']);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('完整证书链');
        app(CertificateMaterial::class)->parseUploaded($fixture['leaf_pem'], $fixture['private_key_pem']);
    }

    public function test_upload_rejects_a_mismatched_private_key(): void
    {
        $first = $this->x509Material();
        $second = $this->x509Material();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('私钥与证书不匹配');
        app(CertificateMaterial::class)->parseUploaded($first['certificate_pem'], $second['private_key_pem']);
    }

    public function test_upload_rejects_an_expired_certificate(): void
    {
        $fixture = $this->x509Material(['node.example.com'], 1);
        Carbon::setTestNow(now()->addDays(2));

        try {
            $this->expectException(InvalidArgumentException::class);
            $this->expectExceptionMessage('证书已过期');
            app(CertificateMaterial::class)->parseUploaded($fixture['certificate_pem'], $fixture['private_key_pem']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_self_signed_material_defaults_to_p384_and_supports_rsa_algorithms(): void
    {
        $material = app(CertificateMaterial::class)->generateSelfSigned(['Node.Example.COM', '*.Example.NET']);
        $parsed = openssl_x509_parse($material['certificate_pem']);
        $details = openssl_pkey_get_details(openssl_pkey_get_private($material['private_key_pem']));

        $this->assertSame(['node.example.com', '*.example.net'], $material['domains']);
        $this->assertSame(365 * 86400, $parsed['validTo_time_t'] - $parsed['validFrom_time_t']);
        $this->assertStringContainsString('DNS:node.example.com, DNS:*.example.net', $parsed['extensions']['subjectAltName']);
        $this->assertTrue(openssl_x509_check_private_key($material['certificate_pem'], $material['private_key_pem']));
        $this->assertSame(OPENSSL_KEYTYPE_EC, $details['type']);
        $this->assertSame('secp384r1', $details['ec']['curve_name']);

        $rsa = app(CertificateMaterial::class)->generateSelfSigned(['rsa.example.com'], CertificateKeyAlgorithm::Rsa2048);
        $rsaDetails = openssl_pkey_get_details(openssl_pkey_get_private($rsa['private_key_pem']));
        $this->assertSame(OPENSSL_KEYTYPE_RSA, $rsaDetails['type']);
        $this->assertSame(2048, $rsaDetails['bits']);
    }

    public function test_upload_rejects_a_corrupted_intermediate_certificate_in_chain(): void
    {
        $fixture = $this->x509ChainMaterial();
        $corrupted = $fixture['leaf_pem']."-----BEGIN CERTIFICATE-----\nINVALID\n-----END CERTIFICATE-----\n";

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('证书链包含无法解析的证书');
        app(CertificateMaterial::class)->parseUploaded($corrupted, $fixture['private_key_pem']);
    }

    public function test_inspect_parses_key_algorithm_fingerprint_and_full_certificate_chain(): void
    {
        $service = app(CertificateMaterial::class);

        $this->assertNull($service->inspect(null));
        $this->assertNull($service->inspect('not-a-certificate'));

        $chainFixture = $this->x509ChainMaterial();
        $chainInfo = $service->inspect($chainFixture['certificate_pem']);
        $this->assertNotNull($chainInfo);
        $this->assertSame('ECDSA P-256', $chainInfo['key_algorithm']);
        $this->assertSame('Nanmonee Test Root', $chainInfo['issuer_label']);
        $this->assertSame(2, $chainInfo['chain_count']);
        $this->assertSame('complete', $chainInfo['chain_status']);
        $this->assertMatchesRegularExpression('/\A([0-9A-F]{2}:){31}[0-9A-F]{2}\z/', $chainInfo['fingerprint_sha256']);
        $this->assertSame('终端证书', $chainInfo['chain'][0]['role']);
        $this->assertTrue($chainInfo['chain'][0]['links_to_next']);
        $this->assertSame('根证书', $chainInfo['chain'][1]['role']);
        $this->assertFalse($chainInfo['chain'][1]['links_to_next']);

        $selfSigned = $service->generateSelfSigned(['p384.example.com'], CertificateKeyAlgorithm::EcdsaP384);
        $selfInfo = $service->inspect($selfSigned['certificate_pem']);
        $this->assertSame('ECDSA P-384', $selfInfo['key_algorithm']);
        $this->assertSame('自签', $selfInfo['issuer_label']);
        $this->assertSame(1, $selfInfo['chain_count']);
        $this->assertSame('self_signed', $selfInfo['chain_status']);
        $this->assertSame('自签证书', $selfInfo['chain'][0]['role']);

        $rsa = $service->generateSelfSigned(['rsa.example.com'], CertificateKeyAlgorithm::Rsa2048);
        $rsaInfo = $service->inspect($rsa['certificate_pem']);
        $this->assertSame('RSA 2048', $rsaInfo['key_algorithm']);
    }

    public function test_wildcards_cover_exactly_one_label_and_never_the_root_or_deeper_names(): void
    {
        $certificate = new Certificate(['domains' => ['*.example.com', 'api.example.net']]);

        $this->assertTrue($certificate->covers('NODE.EXAMPLE.COM'));
        $this->assertTrue($certificate->covers('api.example.net'));
        $this->assertFalse($certificate->covers('example.com'));
        $this->assertFalse($certificate->covers('a.b.example.com'));
        $this->assertFalse($certificate->covers('other.example.net'));
    }

    public function test_only_renewable_sources_enter_the_thirty_day_renewal_window(): void
    {
        $certificate = new Certificate([
            'source' => CertificateSource::SelfSigned,
            'status' => 'active',
            'certificate_pem' => 'certificate',
            'private_key_pem' => 'private',
            'expires_at' => now()->addDays(31),
        ]);
        $this->assertTrue($certificate->usable());
        $this->assertFalse($certificate->needsRenewal());

        $certificate->expires_at = now()->addDays(30);
        $this->assertTrue($certificate->needsRenewal());
        $certificate->source = CertificateSource::Upload;
        $this->assertFalse($certificate->needsRenewal());
        $certificate->status = 'pending';
        $this->assertFalse($certificate->usable());
        $this->assertFalse($certificate->needsRenewal());
    }
}
