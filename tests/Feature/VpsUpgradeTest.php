<?php

namespace Tests\Feature;

use App\Models\NodeRelease;
use App\Models\User;
use App\Models\Vps;
use App\Models\VpsOperation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class VpsUpgradeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Vps $vps;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['is_admin' => true]);
        $this->vps = $this->makeVps();
    }

    public function test_an_admin_registers_a_release(): void
    {
        $this->signIn($this->admin)
            ->post(route('releases.store'), $this->releaseData())
            ->assertRedirect(route('releases.index'));

        $release = NodeRelease::sole();
        $this->assertSame('0.11.0', $release->version);
        $this->assertTrue($release->is_active);
        $this->assertSame(str_repeat('a', 64), $release->node_sha256);
    }

    public function test_a_release_without_a_download_directory_uses_the_github_publish(): void
    {
        $this->signIn($this->admin)
            ->post(route('releases.store'), [...$this->releaseData(), 'download_base' => '', 'version' => '0.11.0-n1'])
            ->assertRedirect(route('releases.index'));

        $release = NodeRelease::sole();
        $this->assertSame(
            'https://github.com/arukas/nanmonee-node/releases/download/node-v0.11.0-n1',
            $release->download_base,
        );
        $this->assertSame(
            'https://github.com/arukas/nanmonee-node/releases/download/node-v0.11.0-n1/nanmonee-node',
            $release->artifactUrl('nanmonee-node'),
        );
    }

    public function test_a_typed_download_directory_still_wins_over_the_github_default(): void
    {
        $this->signIn($this->admin)->post(route('releases.store'), $this->releaseData())->assertRedirect();

        $this->assertSame('https://dl.example.test/nanmonee-node/0.11.0', NodeRelease::sole()->download_base);
    }

    public function test_the_release_form_does_not_demand_a_download_directory(): void
    {
        $this->signIn($this->admin)->get(route('releases.index'))
            ->assertOk()
            // The directory is derivable, so the field is prefilled with an
            // example instead of being marked required.
            ->assertSee('https://github.com/arukas/nanmonee-node/releases/download/node-v0.11.0-n1', escape: false)
            ->assertDontSee('name="download_base" maxlength="255" required', escape: false);
    }

    public function test_a_release_requires_https_digests_and_a_real_version(): void
    {
        $this->signIn($this->admin);

        $this->post(route('releases.store'), [...$this->releaseData(), 'download_base' => 'http://dl.test/x'])
            ->assertSessionHasErrors('download_base');
        $this->post(route('releases.store'), [...$this->releaseData(), 'node_sha256' => 'short'])
            ->assertSessionHasErrors('node_sha256');
        $this->post(route('releases.store'), [...$this->releaseData(), 'version' => 'v0.11'])
            ->assertSessionHasErrors('version');
        // A version the default cannot use must fail on the version, not on the
        // directory that was derived from it.
        $this->post(route('releases.store'), [...$this->releaseData(), 'download_base' => '', 'version' => '0.11'])
            ->assertSessionHasErrors('version');

        $this->assertSame(0, NodeRelease::count());
    }

    public function test_a_version_cannot_be_registered_twice(): void
    {
        $this->release();

        $this->signIn($this->admin)
            ->post(route('releases.store'), $this->releaseData())
            ->assertStatus(422);

        $this->assertSame(1, NodeRelease::count());
    }

    public function test_requesting_an_upgrade_records_the_target_and_an_audit_entry(): void
    {
        $release = $this->release();

        $this->signIn($this->admin)
            ->post(route('vps.upgrade.request', $this->vps), ['node_release_id' => $release->id])
            ->assertRedirect(route('vps.show', $this->vps).'#upgrade');

        $vps = $this->vps->refresh();
        $this->assertSame($release->id, $vps->node_release_id);
        $this->assertNotNull($vps->upgrade_request_id);
        $this->assertNotNull($vps->upgrade_requested_at);
        $this->assertSame($this->admin->id, $vps->upgrade_requested_by);
        $this->assertSame('pending', $vps->upgradeState());
        $this->assertSame('upgrade_requested', VpsOperation::sole()->action);
    }

    public function test_the_release_id_arrives_as_a_string_from_the_form(): void
    {
        $release = $this->release();

        // A browser always posts form fields as strings; the request must not
        // depend on the panel-side value being an int.
        $this->signIn($this->admin)
            ->post(route('vps.upgrade.request', $this->vps), ['node_release_id' => (string) $release->id])
            ->assertRedirect(route('vps.show', $this->vps).'#upgrade')
            ->assertSessionHasNoErrors();

        $this->assertSame($release->id, $this->vps->refresh()->node_release_id);
        $this->assertNotNull($this->vps->refresh()->upgrade_request_id);
    }

    public function test_a_retired_release_cannot_be_chosen(): void
    {
        $release = $this->release(['is_active' => false]);

        $this->signIn($this->admin)
            ->post(route('vps.upgrade.request', $this->vps), ['node_release_id' => $release->id])
            ->assertSessionHasErrors('node_release_id');

        $this->assertNull($this->vps->refresh()->upgrade_request_id);
    }

    public function test_an_outstanding_request_can_be_cancelled_but_not_after_a_result(): void
    {
        $release = $this->release();
        $this->signIn($this->admin)->post(route('vps.upgrade.request', $this->vps), ['node_release_id' => $release->id]);

        $this->post(route('vps.upgrade.cancel', $this->vps))->assertRedirect();
        $this->assertNull($this->vps->refresh()->upgrade_request_id);
        $this->assertSame('idle', $this->vps->upgradeState());

        // A reported outcome is history; it must not be erasable.
        $this->post(route('vps.upgrade.request', $this->vps), ['node_release_id' => $release->id]);
        $this->vps->refresh()->forceFill(['upgrade_outcome' => 'failed'])->save();
        $this->post(route('vps.upgrade.cancel', $this->vps))->assertStatus(409);
    }

    public function test_the_updater_install_script_issues_a_token_and_stores_only_its_hash(): void
    {
        $this->signIn($this->admin)
            ->post(route('vps.updater.install', $this->vps))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/x-shellscript; charset=UTF-8');

        $vps = $this->vps->refresh();
        $this->assertNotNull($vps->updater_token_hash);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $vps->updater_token_hash);
        $this->assertSame('updater_issued', VpsOperation::sole()->action);
    }

    public function test_the_install_script_substitutes_the_identity(): void
    {
        $response = $this->signIn($this->admin)->post(route('vps.updater.install', $this->vps))->assertOk();
        $script = (string) $response->getContent();

        $this->assertStringContainsString('VPS_ID='.$this->vps->id."\n", $script);
        $this->assertStringContainsString('PANEL_URL=https://', $script);
        $this->assertStringNotContainsString('__VPS_ID__', $script);
        $this->assertStringNotContainsString('__TOKEN__', $script);
        $this->assertStringNotContainsString('__PANEL_URL__', $script);

        // The script is the only place the plaintext token exists: what the panel
        // keeps must be its digest, and the digest must match the shipped token.
        preg_match('/^TOKEN=([0-9a-f]{64})$/m', $script, $matches);
        $this->assertNotEmpty($matches, '脚本未包含令牌。');
        $this->assertSame($this->vps->refresh()->updater_token_hash, hash('sha256', $matches[1]));
    }

    public function test_the_vps_page_shows_the_system_status_and_upgrade_state(): void
    {
        $release = $this->release();
        $node = $this->makeNode(['is_active' => true], $this->vps);
        $node->systemStatus()->create([
            'report_protocol' => 'nanmonee-sysinfo-v1',
            'agent_version' => '0.11.0',
            'sampled_at' => now(),
            'reported_at' => now(),
            'cpu_percent' => 12.5,
            'cpu_cores' => 4,
            'memory_total_bytes' => 8 << 30,
            'memory_used_bytes' => 2 << 30,
            'disks' => [['mount' => '/', 'total_bytes' => 100, 'used_bytes' => 80, 'available_bytes' => 20]],
        ]);
        $this->vps->forceFill(['node_release_id' => $release->id])->save();

        $this->signIn($this->admin)->get(route('vps.show', $this->vps))
            ->assertOk()
            ->assertSee('Agent 版本与升级')
            ->assertSee('0.11.0')
            ->assertSee('12.5')
            ->assertSee('80.0');
    }

    public function test_a_node_without_a_report_renders_without_a_status(): void
    {
        $this->makeNode(['is_active' => true], $this->vps);

        $this->signIn($this->admin)->get(route('vps.show', $this->vps))
            ->assertOk()
            ->assertSee('未上报');
    }

    public function test_a_retired_release_cannot_be_retired_twice_or_while_targeted(): void
    {
        $release = $this->release();
        $this->signIn($this->admin);

        $this->vps->forceFill(['node_release_id' => $release->id])->save();
        $this->patch(route('releases.retire', $release))->assertStatus(409);

        $this->vps->forceFill(['node_release_id' => null])->save();
        $this->patch(route('releases.retire', $release))->assertRedirect();
        $this->assertFalse($release->refresh()->is_active);

        $this->patch(route('releases.retire', $release))->assertStatus(409);
    }

    public function test_release_table_has_mobile_card_labels_and_actions(): void
    {
        $release = $this->release();
        $response = $this->signIn($this->admin)->get(route('releases.index'))->assertOk();
        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);

        $this->assertSame(1, $xpath->query('//table[contains(@class, "table-cards") and contains(@class, "release-table")]//th[@scope="row"]//strong[text()="0.11.0"]')->length);
        $this->assertSame(1, $xpath->query('//td[@data-label="下载目录"]')->length);
        $this->assertSame(1, $xpath->query('//td[@data-label="备注"]')->length);
        $this->assertSame(1, $xpath->query('//form[@action="'.route('releases.retire', $release).'"]//button[text()="停用"]')->length);
    }

    public function test_members_cannot_touch_releases_or_upgrades(): void
    {
        $member = User::factory()->create(['is_admin' => false]);
        $release = $this->release();

        $this->signIn($member)->get(route('releases.index'))->assertForbidden();
        $this->post(route('releases.store'), $this->releaseData())->assertForbidden();
        $this->post(route('vps.upgrade.request', $this->vps), ['node_release_id' => $release->id])->assertForbidden();
        $this->post(route('vps.updater.install', $this->vps))->assertForbidden();
    }

    public function test_a_repeated_request_is_rate_limited(): void
    {
        $release = $this->release();
        $this->signIn($this->admin);

        $this->post(route('vps.upgrade.request', $this->vps), ['node_release_id' => $release->id])
            ->assertSessionHas('status', fn (string $status) => str_contains($status, '已登记'));
        $this->post(route('vps.upgrade.request', $this->vps), ['node_release_id' => $release->id])
            ->assertSessionHas('status', fn (string $status) => str_contains($status, '一分钟'));
    }

    private function release(array $overrides = []): NodeRelease
    {
        return NodeRelease::create([...$this->releaseData(), 'is_active' => true, ...$overrides]);
    }

    private function releaseData(): array
    {
        return [
            'version' => '0.11.0',
            'download_base' => 'https://dl.example.test/nanmonee-node/0.11.0',
            'node_sha256' => str_repeat('a', 64),
            'updater_sha256' => str_repeat('b', 64),
            'nodectl_sha256' => str_repeat('c', 64),
            'notes' => '首个上报系统信息的版本',
        ];
    }
}
