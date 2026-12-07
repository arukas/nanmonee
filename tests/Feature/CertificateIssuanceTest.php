<?php

namespace Tests\Feature;

use App\Enums\CertificateKeyAlgorithm;
use App\Models\Certificate;
use App\Services\Certificates\AcmeCertificateIssuer;
use App\Services\Certificates\CertificateIssuanceException;
use App\Services\Certificates\CloudflareDns;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;
use skoerfgen\ACMECert\ACMECert;
use Tests\Support\CertificateFixtures;
use Tests\TestCase;

class CertificateIssuanceTest extends TestCase
{
    use CertificateFixtures;
    use RefreshDatabase;

    public function test_dns01_creates_all_txt_records_and_deletes_only_the_records_it_created(): void
    {
        $material = $this->x509Material(['example.com', '*.example.com']);
        $account = $this->x509Material(['account.example.com']);
        $created = [];
        $deleted = [];
        Http::fake(function (Request $request) use (&$created, &$deleted) {
            if ($request->method() === 'POST') {
                $created[] = $request->data();
                $id = 'record-'.count($created);

                return Http::response(['success' => true, 'errors' => [], 'messages' => [], 'result' => ['id' => $id]]);
            }
            $deleted[] = $request->url();

            return Http::response(['success' => true, 'errors' => [], 'messages' => [], 'result' => ['id' => basename($request->url())]]);
        });

        $dns = Mockery::mock(CloudflareDns::class)->makePartial();
        $dns->shouldReceive('waitUntilVisible')->twice()->andReturn();
        $this->instance(CloudflareDns::class, $dns);

        $acme = Mockery::mock(ACMECert::class);
        $acme->shouldReceive('setLogger')->once()->with(false);
        $acme->shouldReceive('generateECKey')->once()->with('P-384')->andReturn($account['private_key_pem']);
        $acme->shouldReceive('loadAccountKey')->once()->with($account['private_key_pem']);
        $acme->shouldReceive('register')->once()->with(true)->andReturn(['id' => 1]);
        $acme->shouldReceive('generateECKey')->once()->with('P-384')->andReturn($material['private_key_pem']);
        $acme->shouldReceive('getCertificateChain')->once()->andReturnUsing(function (string $key, array $domains, callable $callback) use ($material) {
            $this->assertSame(['example.com', '*.example.com'], array_keys($domains));
            $cleanups = [];
            foreach ([['example.com', 'first-token'], ['*.example.com', 'second-token']] as [$domain, $token]) {
                $cleanups[] = $callback(['domain' => $domain, 'key' => '_acme-challenge.example.com', 'value' => $token]);
            }
            foreach ($cleanups as $cleanup) {
                $cleanup(['domain' => 'example.com', 'key' => '_acme-challenge.example.com']);
            }

            return $material['certificate_pem'];
        });
        $this->instance(ACMECert::class, $acme);

        $certificate = new Certificate([
            'source' => 'dns_01',
            'domains' => ['example.com', '*.example.com'],
            'cloudflare_zone_id' => str_repeat('a', 32),
            'cloudflare_token' => 'cf-secret',
        ]);
        $issued = app(AcmeCertificateIssuer::class)->issue($certificate);

        $this->assertSame(['example.com', '*.example.com'], $issued['domains']);
        $this->assertSame($account['private_key_pem'], $issued['acme_account_key']);
        $this->assertSame(['first-token', 'second-token'], array_column($created, 'content'));
        $this->assertCount(2, $deleted);
        foreach (['record-1', 'record-2'] as $id) {
            $this->assertTrue(collect($deleted)->contains(fn (string $url) => str_ends_with($url, '/'.$id)));
        }
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer cf-secret'));
    }

    public function test_acme_response_must_cover_exactly_the_requested_domains(): void
    {
        $requestedKey = $this->x509Material(['node.example.com']);
        $wrongMaterial = $this->x509Material(['other.example.com'], 2, $requestedKey['private_key_pem']);
        $acme = Mockery::mock(ACMECert::class);
        $acme->shouldReceive('setLogger')->once()->with(false);
        $acme->shouldReceive('generateECKey')->twice()->with('P-384')->andReturn($requestedKey['private_key_pem']);
        $acme->shouldReceive('loadAccountKey')->once();
        $acme->shouldReceive('register')->once()->with(true)->andReturn(['id' => 1]);
        $acme->shouldReceive('getCertificateChain')->once()->andReturn($wrongMaterial['certificate_pem']);
        $this->instance(ACMECert::class, $acme);
        $certificate = new Certificate([
            'source' => 'dns_01',
            'domains' => ['node.example.com'],
            'cloudflare_zone_id' => str_repeat('a', 32),
            'cloudflare_token' => 'cf-secret',
        ]);

        $this->expectException(CertificateIssuanceException::class);
        $this->expectExceptionMessage('CA 返回的证书域名与申请不一致');
        app(AcmeCertificateIssuer::class)->issue($certificate);
    }

    public function test_dns01_uses_configured_rsa_key_algorithm_and_reuses_account_key(): void
    {
        $material = $this->x509Material(['rsa.example.com']);
        $acme = Mockery::mock(ACMECert::class);
        $acme->shouldReceive('setLogger')->once()->with(false);
        $acme->shouldNotReceive('generateECKey');
        $acme->shouldReceive('loadAccountKey')->once()->with('existing-account-key');
        $acme->shouldReceive('register')->once()->with(true)->andReturn(['id' => 1]);
        $acme->shouldReceive('generateRSAKey')->once()->with(4096)->andReturn($material['private_key_pem']);
        $acme->shouldReceive('getCertificateChain')->once()->andReturn($material['certificate_pem']);
        $this->instance(ACMECert::class, $acme);

        $certificate = new Certificate([
            'source' => 'dns_01',
            'key_algorithm' => CertificateKeyAlgorithm::Rsa4096,
            'domains' => ['rsa.example.com'],
            'cloudflare_zone_id' => str_repeat('a', 32),
            'cloudflare_token' => 'cf-secret',
            'acme_account_key' => 'existing-account-key',
        ]);

        $issued = app(AcmeCertificateIssuer::class)->issue($certificate);

        $this->assertSame(['rsa.example.com'], $issued['domains']);
        $this->assertSame('existing-account-key', $issued['acme_account_key']);
    }

    public function test_cloudflare_errors_are_actionable_without_exposing_the_token(): void
    {
        Http::fake(['*' => Http::response(['success' => false, 'errors' => [['code' => 10000, 'message' => 'Denied']], 'messages' => [], 'result' => null], 403)]);

        try {
            app(CloudflareDns::class)->createTxt(str_repeat('a', 32), 'cf-secret', '_acme-challenge.example.com', 'token');
            $this->fail('Cloudflare failure must be rejected.');
        } catch (CertificateIssuanceException $exception) {
            $this->assertSame('Cloudflare TXT 记录创建失败（HTTP 403）。', $exception->getMessage());
            $this->assertStringNotContainsString('cf-secret', $exception->getMessage());
        }
    }

    public function test_cloudflare_requests_disable_redirects_before_credentials_are_sent(): void
    {
        Http::fake(['*' => Http::response(['success' => true, 'errors' => [], 'messages' => [], 'result' => ['id' => 'record-1']])]);
        $redirects = null;
        Http::globalMiddleware(function (callable $handler) use (&$redirects) {
            return function ($request, array $options) use ($handler, &$redirects) {
                $redirects = $options['allow_redirects'] ?? null;

                return $handler($request, $options);
            };
        });

        app(CloudflareDns::class)->createTxt(str_repeat('a', 32), 'cf-secret', '_acme-challenge.example.com', 'token');

        $this->assertFalse($redirects);
    }

    public function test_dns_propagation_times_out_without_an_unbounded_wait(): void
    {
        config(['certificates.dns_timeout_seconds' => 0]);

        $this->expectException(CertificateIssuanceException::class);
        $this->expectExceptionMessage('DNS 记录传播超时');
        app(CloudflareDns::class)->waitUntilVisible('_acme-challenge.example.com', 'token');
    }
}
