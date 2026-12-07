<?php

namespace Tests\Feature;

use App\Enums\NodeProtocol;
use App\Models\Certificate;
use App\Models\Node;
use App\Models\Vps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CertificateFixtures;
use Tests\TestCase;

class ManagedCertificateSyncTest extends TestCase
{
    use CertificateFixtures;
    use RefreshDatabase;

    public function test_managed_certificates_require_capability_and_rotate_the_config_etag(): void
    {
        $certificate = $this->certificate();
        $node = $this->node(NodeProtocol::Hysteria2, $certificate);
        $this->assertTrue($certificate->fresh()->usable());
        $this->assertTrue($node->fresh()->certificate->usable());
        $url = 'https://localhost/api/node/v1/config';

        $this->get($url, $this->headers($node))->assertConflict();
        $response = $this->get($url, $this->capableHeaders($node))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('protocol', 'hysteria2')
            ->assertJsonPath('version', 2)
            ->assertJsonPath('cert_config.cert_mode', 'managed')
            ->assertJsonPath('cert_config.domain', 'node.example.com')
            ->assertJsonPath('cert_config.certificate_id', $certificate->id)
            ->assertJsonPath('cert_config.revision', 1)
            ->assertJsonPath('cert_config.certificate_pem', $certificate->certificate_pem)
            ->assertJsonPath('cert_config.private_key_pem', $certificate->private_key_pem);
        $this->assertArrayNotHasKey('cert_file', $response->json('cert_config'));
        $this->assertArrayNotHasKey('key_file', $response->json('cert_config'));
        $this->assertArrayNotHasKey('private_key', $response->json('tls_settings'));

        $this->get($url, [...$this->capableHeaders($node), 'If-None-Match' => $response->headers->get('ETag')])->assertStatus(304);
        $replacement = $this->x509Material(['node.example.com']);
        $certificate->forceFill([...$replacement, 'revision' => 2])->save();
        $rotated = $this->get($url, [...$this->capableHeaders($node), 'If-None-Match' => $response->headers->get('ETag')])->assertOk()
            ->assertJsonPath('cert_config.revision', 2)
            ->assertJsonPath('cert_config.certificate_pem', $replacement['certificate_pem']);
        $this->assertNotSame($response->headers->get('ETag'), $rotated->headers->get('ETag'));
    }

    public function test_anytls_and_tuic_use_the_same_managed_contract(): void
    {
        foreach ([NodeProtocol::AnyTls, NodeProtocol::Tuic] as $protocol) {
            $certificate = $this->certificate();
            $node = $this->node($protocol, $certificate);
            $this->get('https://localhost/api/node/v1/config', $this->capableHeaders($node))->assertOk()
                ->assertJsonPath('protocol', $protocol->value)
                ->assertJsonPath('cert_config.cert_mode', 'managed')
                ->assertJsonPath('cert_config.certificate_id', $certificate->id);
        }
    }

    public function test_pending_certificates_are_not_served_and_file_mode_remains_unchanged(): void
    {
        $pending = $this->certificate(['status' => 'pending']);
        $node = $this->node(NodeProtocol::AnyTls, $pending);
        $this->get('https://localhost/api/node/v1/config', $this->capableHeaders($node))->assertConflict();

        $legacy = $this->makeNode(['protocol' => 'hysteria2', 'is_active' => true], $node->vps);
        $response = $this->get('https://localhost/api/node/v1/config', $this->headers($legacy))->assertOk()
            ->assertJsonPath('cert_config.cert_mode', 'file')
            ->assertJsonPath('cert_config.cert_file', $legacy->tls_certificate_path)
            ->assertJsonPath('cert_config.key_file', $legacy->tls_private_key_path);
        $this->assertArrayNotHasKey('certificate_pem', $response->json('cert_config'));
        $this->assertArrayNotHasKey('private_key_pem', $response->json('cert_config'));
    }

    private function certificate(array $overrides = []): Certificate
    {
        return Certificate::forceCreate([
            'name' => '同步证书',
            'source' => 'self_signed',
            'domains' => ['node.example.com'],
            'status' => 'active',
            'issued_at' => now(),
            'expires_at' => now()->addDay(),
            'revision' => 1,
            ...$this->x509Material(['node.example.com']),
            ...$overrides,
        ]);
    }

    private function node(NodeProtocol $protocol, Certificate $certificate): Node
    {
        return $this->makeNode([
            'protocol' => $protocol,
            'server_name' => 'node.example.com',
            'certificate_id' => $certificate->id,
            'tls_certificate_path' => null,
            'tls_private_key_path' => null,
            'is_active' => true,
        ], Vps::query()->first() ?? $this->makeVps());
    }

    private function headers(Node $node): array
    {
        return [
            'X-Nanmonee-Node-Id' => (string) $node->id,
            'Authorization' => 'Bearer '.$node->api_key,
        ];
    }

    private function capableHeaders(Node $node): array
    {
        return [...$this->headers($node), 'X-Nanmonee-Managed-Cert' => 'nanmonee-managed-cert-v1'];
    }
}
