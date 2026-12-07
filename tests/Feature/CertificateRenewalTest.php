<?php

namespace Tests\Feature;

use App\Enums\CertificateKeyAlgorithm;
use App\Enums\CertificateSource;
use App\Jobs\RenewCertificate;
use App\Models\Certificate;
use App\Services\Certificates\AcmeCertificateIssuer;
use App\Services\Certificates\CertificateIssuanceException;
use App\Services\Certificates\CertificateIssuer;
use App\Services\Certificates\CertificateMaterial;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\Support\CertificateFixtures;
use Tests\TestCase;

class CertificateRenewalTest extends TestCase
{
    use CertificateFixtures;
    use RefreshDatabase;

    public function test_self_signed_renewal_replaces_both_files_and_increments_revision(): void
    {
        $certificate = $this->certificate(CertificateSource::SelfSigned, [
            'key_algorithm' => CertificateKeyAlgorithm::Rsa2048,
        ]);
        $originalCertificate = $certificate->certificate_pem;
        $originalPrivateKey = $certificate->private_key_pem;

        $renewed = app(CertificateIssuer::class)->issue($certificate);

        $this->assertSame('active', $renewed->status);
        $this->assertSame(2, $renewed->revision);
        $this->assertNotSame($originalCertificate, $renewed->certificate_pem);
        $this->assertNotSame($originalPrivateKey, $renewed->private_key_pem);
        $this->assertNull($renewed->last_error);
        $this->assertTrue(openssl_x509_check_private_key($renewed->certificate_pem, $renewed->private_key_pem));
        $this->assertSame('RSA 2048', $renewed->inspection()['key_algorithm']);
    }

    public function test_failed_renewal_keeps_the_old_working_certificate_and_a_safe_error(): void
    {
        $certificate = $this->certificate(CertificateSource::Dns01);
        $certificate->forceFill(['cloudflare_token' => 'cf-secret'])->save();
        $original = $certificate->fresh();
        $issuer = Mockery::mock(AcmeCertificateIssuer::class);
        $issuer->shouldReceive('issue')->once()->andThrow(new CertificateIssuanceException('ACME dns-01 验证失败。'));
        $this->instance(AcmeCertificateIssuer::class, $issuer);

        try {
            app(CertificateIssuer::class)->issue($certificate);
            $this->fail('A failed issuance must make the job fail.');
        } catch (CertificateIssuanceException $exception) {
            $this->assertSame('ACME dns-01 验证失败。', $exception->getMessage());
        }

        $failed = $certificate->fresh();
        $this->assertSame($original->certificate_pem, $failed->certificate_pem);
        $this->assertSame($original->private_key_pem, $failed->private_key_pem);
        $this->assertSame(1, $failed->revision);
        $this->assertSame('active', $failed->status);
        $this->assertSame('ACME dns-01 验证失败。', $failed->last_error);
        $this->assertNotNull($failed->last_attempt_at);
    }

    public function test_due_command_queues_renewals_and_hourly_retries_but_never_uploaded_certificates(): void
    {
        Queue::fake();
        $due = $this->certificate(CertificateSource::SelfSigned, ['expires_at' => now()->addDays(30)]);
        $this->certificate(CertificateSource::SelfSigned, ['expires_at' => now()->addDays(30)->addSecond()]);
        $this->certificate(CertificateSource::Upload, ['expires_at' => now()->addDay()]);
        $retry = $this->certificate(CertificateSource::Dns01, [
            'status' => 'failed',
            'certificate_pem' => null,
            'private_key_pem' => null,
            'expires_at' => null,
            'last_attempt_at' => now()->subHour(),
        ]);
        $this->certificate(CertificateSource::Dns01, [
            'status' => 'failed',
            'certificate_pem' => null,
            'private_key_pem' => null,
            'expires_at' => null,
            'last_attempt_at' => now()->subHour()->addSecond(),
        ]);

        $this->artisan('certificates:renew-due')->assertSuccessful();

        Queue::assertCount(2);
        Queue::assertPushed(RenewCertificate::class, fn (RenewCertificate $job) => $job->certificateId === $due->id);
        Queue::assertPushed(RenewCertificate::class, fn (RenewCertificate $job) => $job->certificateId === $retry->id);
    }

    private function certificate(CertificateSource $source, array $overrides = []): Certificate
    {
        $material = app(CertificateMaterial::class)->generateSelfSigned(['node.example.com']);

        return Certificate::forceCreate([
            'name' => '证书 '.bin2hex(random_bytes(3)),
            'source' => $source,
            'status' => 'active',
            'revision' => 1,
            ...$material,
            ...$overrides,
        ]);
    }
}
