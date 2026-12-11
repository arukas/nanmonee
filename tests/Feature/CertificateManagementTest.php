<?php

namespace Tests\Feature;

use App\Enums\CertificateKeyAlgorithm;
use App\Enums\CertificateSource;
use App\Jobs\RenewCertificate;
use App\Models\Certificate;
use App\Models\CertificateOperation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CertificateFixtures;
use Tests\TestCase;

class CertificateManagementTest extends TestCase
{
    use CertificateFixtures;
    use RefreshDatabase;

    public function test_admin_can_upload_a_real_certificate_chain_and_private_key_files(): void
    {
        $fixture = $this->x509Material(['node.example.com']);
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);

        $this->get(route('certificates.index'))->assertOk()->assertSee('还没有证书');
        $this->post(route('certificates.store'), [
            'name' => '生产证书',
            'source' => 'upload',
            'certificate_file' => UploadedFile::fake()->createWithContent('fullchain.pem', $fixture['certificate_pem']),
            'private_key_file' => UploadedFile::fake()->createWithContent('privkey.pem', $fixture['private_key_pem']),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $certificate = Certificate::sole();
        $this->assertSame(CertificateSource::Upload, $certificate->source);
        $this->assertSame(['node.example.com'], $certificate->domains);
        $this->assertSame('active', $certificate->status);
        $this->assertSame(1, $certificate->revision);
        $this->assertNotSame($fixture['private_key_pem'], DB::table('certificates')->value('private_key_pem'));

        $operation = CertificateOperation::sole();
        $this->assertSame($admin->id, $operation->actor_id);
        $this->assertSame('created', $operation->action);
        foreach ([$fixture['private_key_pem'], 'private_key_pem', 'cloudflare_token', 'acme_account_key'] as $secret) {
            $this->assertStringNotContainsString($secret, $operation->toJson());
        }
        $this->get(route('certificates.edit', $certificate))->assertOk()->assertDontSee($fixture['private_key_pem']);
    }

    public function test_admin_can_create_a_self_signed_certificate_with_normalized_domains(): void
    {
        $this->signIn(User::factory()->admin()->create());

        $this->get(route('certificates.create'))->assertOk()
            ->assertSee('data-self-signed="1"', false)
            ->assertSee('⚠ 自签证书')
            ->assertSee('role="alert"', false)
            ->assertSee('自签证书存在被中间人攻击（MITM）的危险');

        $this->post(route('certificates.store'), [
            'name' => '内部自签',
            'source' => 'self_signed',
            'domains' => "Node.Example.COM\n*.example.net, node.example.com",
        ])->assertSessionHasNoErrors()->assertRedirect();

        $certificate = Certificate::sole();
        $this->get(route('certificates.index'))->assertOk()
            ->assertSee('badge-warning', false)
            ->assertSee('⚠ 自签证书');
        $this->assertSame(CertificateSource::SelfSigned, $certificate->source);
        $this->assertSame(CertificateKeyAlgorithm::EcdsaP384, $certificate->key_algorithm);
        $this->assertSame(['node.example.com', '*.example.net'], $certificate->domains);
        $this->assertTrue($certificate->usable());
        $this->assertTrue(openssl_x509_check_private_key($certificate->certificate_pem, $certificate->private_key_pem));
        $this->assertSame('ECDSA P-384', $certificate->inspection()['key_algorithm']);
        $this->assertSame(1, $certificate->revision);
    }

    public function test_admin_can_choose_rsa_algorithm_and_p256_is_not_allowed(): void
    {
        $this->signIn(User::factory()->admin()->create());

        $this->get(route('certificates.create'))
            ->assertOk()
            ->assertSee('ECDSA P-384')
            ->assertSee('RSA 2048')
            ->assertSee('RSA 4096')
            ->assertDontSee('ecdsa_p256');

        $this->post(route('certificates.store'), [
            'name' => '禁止 P256',
            'source' => 'self_signed',
            'domains' => 'node.example.com',
            'key_algorithm' => 'ecdsa_p256',
        ])->assertSessionHasErrors('key_algorithm');
        $this->assertDatabaseCount('certificates', 0);

        $this->post(route('certificates.store'), [
            'name' => 'RSA 自签',
            'source' => 'self_signed',
            'domains' => 'rsa.example.com',
            'key_algorithm' => 'rsa_2048',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $certificate = Certificate::sole();
        $this->assertSame(CertificateKeyAlgorithm::Rsa2048, $certificate->key_algorithm);
        $this->assertSame('RSA 2048', $certificate->inspection()['key_algorithm']);
    }

    public function test_index_and_edit_pages_display_encryption_format_and_chain_without_exposing_private_keys(): void
    {
        $chain = $this->x509ChainMaterial();
        $uploaded = Certificate::forceCreate([
            'name' => '线上链证书',
            'source' => CertificateSource::Dns01,
            'key_algorithm' => CertificateKeyAlgorithm::EcdsaP384,
            'domains' => ['node.example.com'],
            'certificate_pem' => $chain['certificate_pem'],
            'private_key_pem' => $chain['private_key_pem'],
            'cloudflare_zone_id' => str_repeat('a', 32),
            'cloudflare_token' => 'cf-secret',
            'status' => 'active',
            'issued_at' => now()->subDay(),
            'expires_at' => now()->addDays(60),
            'revision' => 1,
        ]);
        $pending = Certificate::forceCreate([
            'name' => '等待签发',
            'source' => CertificateSource::Dns01,
            'key_algorithm' => CertificateKeyAlgorithm::Rsa3072,
            'domains' => ['pending.example.com'],
            'cloudflare_zone_id' => str_repeat('b', 32),
            'cloudflare_token' => 'cf-secret',
            'status' => 'pending',
            'revision' => 1,
        ]);

        $this->signIn(User::factory()->admin()->create());

        $this->get(route('certificates.index'))
            ->assertOk()
            ->assertSee('ECDSA P-256 · Nanmonee Test Root · 2 级链')
            ->assertSee('目标 RSA 3072 · 尚未签发')
            ->assertDontSee('PRIVATE KEY');

        $this->get(route('certificates.edit', $uploaded))
            ->assertOk()
            ->assertSee('ECDSA P-256')
            ->assertSee('下次续期将使用 ECDSA P-384')
            ->assertSee('Nanmonee Test Root')
            ->assertSee('共 2 级 · 完整')
            ->assertSee('#1 终端证书')
            ->assertSee('#2 根证书')
            ->assertSee($uploaded->inspection()['fingerprint_sha256'])
            ->assertDontSee('PRIVATE KEY')
            ->assertDontSee($chain['private_key_pem']);

        $this->get(route('certificates.edit', $pending))
            ->assertOk()
            ->assertSee('RSA 3072（待签发）')
            ->assertSee('尚未获取证书材料');

        $this->put(route('certificates.update', $uploaded), [
            'name' => '线上链证书',
            'source' => 'dns_01',
            'domains' => 'node.example.com',
            'key_algorithm' => 'rsa_4096',
            'cloudflare_zone_id' => str_repeat('a', 32),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(CertificateKeyAlgorithm::Rsa4096, $uploaded->fresh()->key_algorithm);
        $this->assertSame(1, $uploaded->fresh()->revision);
    }

    public function test_dns01_is_saved_with_encrypted_credentials_and_dispatches_a_leak_free_job(): void
    {
        Queue::fake();
        $this->signIn(User::factory()->admin()->create());

        $this->post(route('certificates.store'), [
            'name' => '通配符证书',
            'source' => 'dns_01',
            'domains' => 'example.com, *.example.com',
            'cloudflare_zone_id' => str_repeat('a', 32),
            'cloudflare_token' => 'cf-secret',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $certificate = Certificate::sole();
        $this->assertSame('pending', $certificate->status);
        $this->assertSame('cf-secret', $certificate->cloudflare_token);
        $this->assertNotSame('cf-secret', DB::table('certificates')->value('cloudflare_token'));
        Queue::assertPushed(RenewCertificate::class, fn (RenewCertificate $job) => $job->certificateId === $certificate->id);
        $this->assertStringNotContainsString('cf-secret', CertificateOperation::sole()->toJson());
    }

    public function test_members_and_guests_cannot_manage_certificates(): void
    {
        $certificate = $this->certificate();
        foreach (['guest', 'member'] as $actor) {
            if ($actor === 'member') {
                $member = User::factory()->create();
                $this->signIn($member);
                $this->get(route('usage'))->assertOk()->assertDontSee(route('certificates.index'));
            }
            $index = $this->get(route('certificates.index'));
            $store = $this->post(route('certificates.store'), ['name' => '越权', 'source' => 'self_signed', 'domains' => 'node.example.com']);
            $update = $this->put(route('certificates.update', $certificate), ['name' => '越权']);
            if ($actor === 'member') {
                $index->assertForbidden();
                $store->assertForbidden();
                $update->assertForbidden();
            } else {
                $index->assertRedirect(route('login'));
                $store->assertRedirect(route('login'));
                $update->assertRedirect(route('login'));
            }
        }
        $this->assertDatabaseCount('certificates', 1);
    }

    public function test_invalid_domains_and_pem_are_rejected_without_flashing_secrets(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $this->post(route('certificates.store'), [
            'name' => '错误自签', 'source' => 'self_signed', 'domains' => 'bad..example.com',
        ])->assertSessionHasErrors('domains');
        $this->post(route('certificates.store'), [
            'name' => '错误上传', 'source' => 'upload', 'certificate_pem' => 'certificate-secret', 'private_key_pem' => 'private-secret',
        ])->assertSessionHasErrors('certificate_pem')
            ->assertSessionMissing('_old_input.certificate_pem')
            ->assertSessionMissing('_old_input.private_key_pem');
        $this->assertDatabaseCount('certificates', 0);
    }

    public function test_non_string_certificate_sources_are_rejected_instead_of_causing_a_server_error(): void
    {
        $this->signIn(User::factory()->admin()->create());

        $this->post(route('certificates.store'), ['name' => '非法来源', 'source' => ['upload']])
            ->assertSessionHasErrors('source');
        $this->assertDatabaseCount('certificates', 0);
    }

    public function test_uploaded_replacement_must_keep_all_referencing_node_names_covered(): void
    {
        $certificate = $this->certificate();
        $node = $this->makeNode([
            'protocol' => 'anytls',
            'server_name' => 'node.example.com',
            'certificate_id' => $certificate->id,
            'tls_certificate_path' => null,
            'tls_private_key_path' => null,
        ]);
        $this->signIn(User::factory()->admin()->create());
        $wrong = $this->x509Material(['other.example.com']);

        $this->put(route('certificates.update', $certificate), [
            'name' => $certificate->name,
            'source' => 'upload',
            'certificate_pem' => $wrong['certificate_pem'],
            'private_key_pem' => $wrong['private_key_pem'],
        ])->assertSessionHasErrors('certificate_pem');
        $this->assertSame(1, $certificate->fresh()->revision);

        $replacement = $this->x509Material(['node.example.com']);
        $this->put(route('certificates.update', $certificate), [
            'name' => '已替换',
            'source' => 'upload',
            'certificate_pem' => $replacement['certificate_pem'],
            'private_key_pem' => $replacement['private_key_pem'],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(2, $certificate->fresh()->revision);
        $this->assertSame('已替换', $certificate->fresh()->name);

        $this->delete(route('certificates.destroy', $certificate))->assertSessionHasErrors('certificate');
        $node->delete();
        $this->delete(route('certificates.destroy', $certificate))->assertSessionHasNoErrors()->assertRedirect(route('certificates.index'));
        $this->assertDatabaseCount('certificates', 0);
        $this->assertNull(CertificateOperation::where('action', 'deleted')->sole()->certificate_id);
    }

    public function test_manual_renewal_is_queued_only_for_managed_sources(): void
    {
        Queue::fake();
        $certificate = $this->certificate(['source' => 'self_signed']);
        $this->signIn(User::factory()->admin()->create());

        $this->post(route('certificates.renew', $certificate))->assertSessionHasNoErrors()->assertRedirect();
        Queue::assertPushed(RenewCertificate::class, fn (RenewCertificate $job) => $job->certificateId === $certificate->id);
        $this->assertSame('renewal_queued', CertificateOperation::where('action', 'renewal_queued')->sole()->action);

        $upload = $this->certificate(['source' => 'upload']);
        $this->post(route('certificates.renew', $upload))->assertSessionHasErrors('certificate');
        Queue::assertCount(1);
    }

    private function certificate(array $overrides = []): Certificate
    {
        $material = $this->x509Material(['node.example.com']);

        return Certificate::forceCreate([
            'name' => '已有证书',
            'source' => 'upload',
            'domains' => ['node.example.com'],
            'status' => 'active',
            'revision' => 1,
            ...$material,
            ...$overrides,
        ]);
    }
}
