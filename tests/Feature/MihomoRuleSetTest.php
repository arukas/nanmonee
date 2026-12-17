<?php

namespace Tests\Feature;

use App\Enums\NodeProtocol;
use App\Enums\ResetMode;
use App\Models\AccessGroup;
use App\Models\MemberAssignment;
use App\Models\Plan;
use App\Models\SiteResetSetting;
use App\Models\User;
use App\Services\MemberCredentialService;
use App\Services\MihomoRuleSetSync;
use App\Subscriptions\SubscriptionFormat;
use App\Subscriptions\SubscriptionTemplates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class MihomoRuleSetTest extends TestCase
{
    use RefreshDatabase;

    private string $storageDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->storageDir = storage_path('framework/testing/mihomo-rules-'.bin2hex(random_bytes(4)));
        config([
            'app.url' => 'https://panel.example.com',
            'mihomo-rules.storage_path' => $this->storageDir,
            'mihomo-rules.min_bytes' => 16,
            'mihomo-rules.max_bytes' => 1024 * 1024,
            'mihomo-rules.sets' => [
                'cn-domain' => 'https://upstream.example/cn-domain.mrs',
                'cn-ip' => 'https://upstream.example/cn-ip.mrs',
            ],
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storageDir);
        parent::tearDown();
    }

    public function test_sync_command_downloads_valid_mrs_files_and_skips_unchanged_rewrites(): void
    {
        $domainBody = MihomoRuleSetSync::ZSTD_MAGIC.str_repeat('D', 128);
        $ipBody = MihomoRuleSetSync::ZSTD_MAGIC.str_repeat('I', 64);

        Http::fake([
            'https://upstream.example/cn-domain.mrs' => Http::response($domainBody, 200),
            'https://upstream.example/cn-ip.mrs' => Http::response($ipBody, 200),
        ]);

        $this->artisan('rules:sync-mihomo')
            ->expectsOutputToContain('cn-domain: updated')
            ->expectsOutputToContain('cn-ip: updated')
            ->assertSuccessful();

        $this->assertSame($domainBody, file_get_contents($this->storageDir.'/cn-domain.mrs'));
        $this->assertSame($ipBody, file_get_contents($this->storageDir.'/cn-ip.mrs'));

        $this->artisan('rules:sync-mihomo')
            ->expectsOutputToContain('cn-domain: unchanged')
            ->expectsOutputToContain('cn-ip: unchanged')
            ->assertSuccessful();
    }

    public function test_sync_rejects_corrupt_or_failed_upstream_without_clobbering_existing_files(): void
    {
        $validBody = MihomoRuleSetSync::ZSTD_MAGIC.str_repeat('A', 64);
        mkdir($this->storageDir, 0755, true);
        file_put_contents($this->storageDir.'/cn-domain.mrs', $validBody);

        Http::fake([
            'https://upstream.example/cn-domain.mrs' => Http::response('not-a-zstd-mrs-payload-at-all', 200),
            'https://upstream.example/cn-ip.mrs' => Http::response('', 503),
        ]);

        $this->artisan('rules:sync-mihomo')
            ->expectsOutputToContain('cn-domain:')
            ->expectsOutputToContain('cn-ip:')
            ->assertFailed();

        $this->assertSame($validBody, file_get_contents($this->storageDir.'/cn-domain.mrs'));
        $this->assertFileDoesNotExist($this->storageDir.'/cn-ip.mrs');
    }

    public function test_sync_command_rejects_unknown_rule_set_name(): void
    {
        $this->artisan('rules:sync-mihomo', ['name' => 'unknown'])->assertFailed();
    }

    public function test_public_mrs_endpoint_enforces_https_whitelist_etag_and_stateless_headers(): void
    {
        $this->get('http://panel.example.com/rules/cn-domain.mrs')->assertBadRequest();
        $this->get('https://panel.example.com/rules/cn-domain.mrs')->assertNotFound();
        $this->get('https://panel.example.com/rules/evil.mrs')->assertNotFound();

        $payload = MihomoRuleSetSync::ZSTD_MAGIC.str_repeat('R', 96);
        mkdir($this->storageDir, 0755, true);
        file_put_contents($this->storageDir.'/cn-domain.mrs', $payload);

        $response = $this->get('https://panel.example.com/rules/cn-domain.mrs')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/octet-stream')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'no-referrer');

        $this->assertSame($payload, $response->streamedContent());
        $this->assertFalse($response->headers->has('Set-Cookie'));
        $etag = $response->headers->get('ETag');
        $this->assertSame('"'.hash('sha256', $payload).'"', $etag);
        $this->assertDatabaseCount('subscription_request_logs', 0);

        $this->withHeaders(['If-None-Match' => $etag])
            ->get('https://panel.example.com/rules/cn-domain.mrs')
            ->assertStatus(304)
            ->assertHeader('ETag', $etag);
    }

    public function test_mihomo_template_expands_origin_for_allowed_domains_and_blocks_host_spoofing(): void
    {
        SiteResetSetting::findOrFail(1)->forceFill([
            'subscription_domains' => ['sub.example.com'],
        ])->save();

        $admin = User::factory()->admin()->create();
        $group = AccessGroup::create(['name' => '规则组', 'is_active' => true]);
        $plan = Plan::create(['name' => '套餐', 'quota_gib' => 10, 'reset_mode' => ResetMode::Never, 'is_active' => true]);
        $plan->accessGroups()->attach($group);

        $member = User::factory()->create();
        MemberAssignment::forceCreate([
            'user_id' => $member->id,
            'plan_id' => $plan->id,
            'upload_bytes' => 0,
            'download_bytes' => 0,
            'assigned_at' => now(),
            'expires_at' => null,
        ]);
        app(MemberCredentialService::class)->create($admin, $member);
        $token = $member->credential()->firstOrFail()->subscription_token;

        $vps = $this->makeVps(['name' => 'jp-1', 'public_address' => '203.0.113.10']);
        $node = $this->makeNode([
            'name' => 'JP-1',
            'protocol' => NodeProtocol::Vless,
            'port' => 443,
            'server_name' => 'www.apple.com',
            'reality_public_key' => str_repeat('E', 43),
            'reality_short_id' => '0123456789abcdef',
            'is_active' => true,
        ], $vps);
        $node->accessGroups()->attach($group);

        $template = <<<'YAML'
mode: rule
rule-providers:
  cn_domain:
    type: http
    behavior: domain
    format: mrs
    url: "{{origin}}/rules/cn-domain.mrs"
    path: ./rule-set/cn-domain.mrs
    interval: 86400
    proxy: DIRECT
proxies: {{nodes}}
proxy-groups: [{"name":"PROXY","type":"select","proxies":[{{node_names}}]}]
rules:
  - "RULE-SET,cn_domain,DIRECT"
  - "MATCH,PROXY"
YAML;

        app(SubscriptionTemplates::class)->saveChecked(SubscriptionFormat::Mihomo, null, $template);

        $primary = Yaml::parse($this->get('https://panel.example.com/api/subscriptions/mihomo?token='.$token)->assertOk()->getContent());
        $this->assertSame('https://panel.example.com/rules/cn-domain.mrs', $primary['rule-providers']['cn_domain']['url']);

        $backup = Yaml::parse($this->get('https://sub.example.com/api/subscriptions/mihomo?token='.$token)->assertOk()->getContent());
        $this->assertSame('https://sub.example.com/rules/cn-domain.mrs', $backup['rule-providers']['cn_domain']['url']);

        $spoofed = Yaml::parse($this->get('https://evil.example/api/subscriptions/mihomo?token='.$token)->assertOk()->getContent());
        $this->assertSame('https://panel.example.com/rules/cn-domain.mrs', $spoofed['rule-providers']['cn_domain']['url']);
    }
}
