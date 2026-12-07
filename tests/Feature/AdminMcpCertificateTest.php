<?php

namespace Tests\Feature;

use App\Jobs\RenewCertificate;
use App\Models\AdminMcpToken;
use App\Models\Certificate;
use App\Models\User;
use App\Services\Certificates\CertificateIssuer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AdminMcpClient;
use Tests\Support\CertificateFixtures;
use Tests\TestCase;

class AdminMcpCertificateTest extends TestCase
{
    use AdminMcpClient;
    use CertificateFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin-mcp.enabled' => true]);
    }

    public function test_certificate_upload_files_and_pem_reuse_validation_and_node_reference_protection(): void
    {
        [$token] = $this->issueMcpToken(User::factory()->admin()->create(), [AdminMcpToken::MANAGE]);
        $material = $this->x509ChainMaterial();
        $this->mcpTool($token, 'certificate_options')->assertOk()
            ->assertJsonPath('result.structuredContent.file_size_limits_bytes.private_key', 131072);
        $create = [
            'name' => '测试证书', 'source' => 'upload', 'certificate_base64' => base64_encode($material['certificate_pem']),
            'private_key_base64' => base64_encode($material['private_key_pem']), 'idempotency_key' => 'upload-base64',
        ];
        $this->mcpTool($token, 'certificate_create', [
            ...$create, 'private_key_base64' => base64_encode(str_repeat('x', 131073)), 'idempotency_key' => 'file-limit',
        ], secure: true)->assertOk()->assertJsonPath('result.structuredContent.fields', ['private_key_base64']);
        $id = $this->mcpTool($token, 'certificate_create', $create, secure: true)->assertOk()
            ->assertJsonPath('result.isError', false)->assertDontSee('PRIVATE KEY')->json('result.structuredContent.certificate_id');
        $node = $this->makeNode([
            'protocol' => 'anytls', 'server_name' => 'node.example.com',
            'certificate_id' => $id, 'tls_certificate_path' => null, 'tls_private_key_path' => null,
        ]);
        $this->mcpTool($token, 'certificates_list')->assertOk()->assertJsonPath('result.structuredContent.rows.0.nodes_count', 1);
        $this->mcpTool($token, 'certificate_get', ['certificate_id' => $id])->assertOk()
            ->assertJsonCount(2, 'result.structuredContent.chain')->assertJsonPath('result.structuredContent.nodes.0.id', $node->id)
            ->assertDontSee('PRIVATE KEY');
        $wrong = $this->x509Material(['other.example.com']);
        $update = ['certificate_id' => $id, 'name' => '新证书', 'source' => 'upload'];
        $this->mcpTool($token, 'certificate_update', [
            ...$update, ...$wrong, 'idempotency_key' => 'wrong-domain',
        ], secure: true)->assertOk()->assertJsonPath('result.structuredContent.fields', ['certificate_pem']);
        $this->mcpTool($token, 'certificate_update', [
            ...$update, ...$this->x509Material(), 'idempotency_key' => 'updated',
        ], secure: true)->assertOk()->assertJsonPath('result.structuredContent.revision', 2);
        $this->mcpTool($token, 'certificate_delete', ['certificate_id' => $id, 'idempotency_key' => 'blocked-delete'])->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'conflict');

        $node->forceFill(['certificate_id' => null, 'tls_certificate_path' => '/etc/test/fullchain.pem', 'tls_private_key_path' => '/etc/test/privkey.pem'])->save();
        $delete = ['certificate_id' => $id, 'idempotency_key' => 'delete'];
        $first = $this->mcpTool($token, 'certificate_delete', $delete)->assertOk()->assertJsonPath('result.isError', false);
        $this->mcpTool($token, 'certificate_delete', $delete)->assertOk()
            ->assertJsonPath('result.structuredContent.call_id', $first->json('result.structuredContent.call_id'));
        $this->assertDatabaseMissing('certificates', ['id' => $id]);
        $this->assertStringNotContainsString($material['private_key_pem'], DB::table('admin_mcp_calls')->get()->toJson());
    }

    public function test_self_signed_renewal_uses_one_queue_request_and_status_reads_the_new_revision(): void
    {
        Queue::fake();
        [$token] = $this->issueMcpToken(User::factory()->admin()->create(), [AdminMcpToken::MANAGE]);
        $id = $this->mcpTool($token, 'certificate_create', [
            'name' => '自签验收', 'source' => 'self_signed', 'domains' => 'node.example.com', 'key_algorithm' => 'ecdsa_p384', 'idempotency_key' => 'self-signed',
        ], secure: true)->assertOk()->assertJsonPath('result.structuredContent.status', 'active')->json('result.structuredContent.certificate_id');

        $renew = ['certificate_id' => $id, 'idempotency_key' => 'renew'];
        $accepted = $this->mcpTool($token, 'certificate_renew', $renew)->assertOk()
            ->assertJsonPath('result.structuredContent.status', 'queued')->assertJsonPath('result.structuredContent.current_revision', 1);
        $this->mcpTool($token, 'certificate_renew', $renew)->assertOk()
            ->assertJsonPath('result.structuredContent.call_id', $accepted->json('result.structuredContent.call_id'));
        Queue::assertPushed(RenewCertificate::class, 1);
        Queue::assertPushed(RenewCertificate::class, fn (RenewCertificate $job): bool => $job->certificateId === $id && $job->afterCommit);
        (new RenewCertificate($id))->handle(app(CertificateIssuer::class));
        $this->mcpTool($token, 'certificate_get', ['certificate_id' => $id, 'after_revision' => 1])->assertOk()
            ->assertJsonPath('result.structuredContent.renewal_observed', true)
            ->assertJsonPath('result.structuredContent.revision', 2)
            ->assertJsonPath('result.structuredContent.status', 'active');
    }

    public function test_dns01_submission_returns_pending_and_never_reveals_the_provider_credential(): void
    {
        Queue::fake();
        [$token] = $this->issueMcpToken(User::factory()->admin()->create(), [AdminMcpToken::MANAGE]);
        $secret = 'isolated-provider-credential';
        $id = $this->mcpTool($token, 'certificate_create', [
            'name' => 'DNS 测试', 'source' => 'dns_01', 'domains' => 'dns.example.com', 'cloudflare_zone_id' => str_repeat('a', 32),
            'cloudflare_token' => $secret, 'idempotency_key' => 'dns',
        ], secure: true)->assertOk()->assertJsonPath('result.structuredContent.status', 'pending')->assertDontSee($secret)
            ->json('result.structuredContent.certificate_id');
        $this->mcpTool($token, 'certificate_get', ['certificate_id' => $id])->assertOk()
            ->assertJsonPath('result.structuredContent.has_cloudflare_token', true)->assertDontSee($secret);
        $this->assertSame($secret, Certificate::findOrFail($id)->cloudflare_token);
        $this->assertStringNotContainsString($secret, Certificate::findOrFail($id)->getRawOriginal('cloudflare_token'));
        $this->assertStringNotContainsString($secret, DB::table('admin_mcp_calls')->get()->toJson());
        Queue::assertPushed(RenewCertificate::class, 1);
    }
}
