<?php

namespace Tests\Feature;

use App\Models\AdminMcpToken;
use App\Models\NodeRelease;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\AdminMcpClient;
use Tests\TestCase;

class AdminMcpReleaseTest extends TestCase
{
    use AdminMcpClient;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin-mcp.enabled' => true]);
    }

    public function test_release_mutations_share_validation_and_reference_protection_with_web(): void
    {
        $admin = User::factory()->admin()->create();
        [$manage] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);
        [$ops] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE, AdminMcpToken::OPERATIONS]);

        $inputs = [
            'version' => '0.19.2-test',
            'node_sha256' => str_repeat('a', 64), 'updater_sha256' => str_repeat('b', 64), 'nodectl_sha256' => str_repeat('c', 64),
        ];
        $create = [...$inputs, 'idempotency_key' => 'register'];
        $this->mcpTool($manage, 'node_release_create', $create)->assertBadRequest();
        $this->mcpTool($ops, 'node_release_create', [...$create, 'node_sha256' => 'bad', 'idempotency_key' => 'invalid'])
            ->assertOk()->assertJsonPath('result.structuredContent.fields', ['node_sha256']);
        $id = $this->mcpTool($ops, 'node_release_create', $create)->assertOk()->json('result.structuredContent.node_release_id');
        $this->mcpTool($ops, 'node_release_create', $create)->assertOk()->assertJsonPath('result.structuredContent.node_release_id', $id);
        $this->mcpTool($manage, 'node_releases_list')->assertOk()
            ->assertJsonPath('result.structuredContent.rows.0.download_base', NodeRelease::githubDownloadBase('0.19.2-test'));
        $release = NodeRelease::findOrFail($id);
        $this->signIn($admin)->put(route('releases.update', $release), [...$inputs, 'download_base' => 'https://mirror.example/isolated/'])
            ->assertRedirect(route('releases.index'));
        $vps = $this->makeVps(['node_release_id' => $id]);
        $target = ['node_release_id' => $id];
        $this->mcpTool($manage, 'node_release_get', $target)->assertOk()
            ->assertJsonPath('result.structuredContent.download_base', 'https://mirror.example/isolated')
            ->assertJsonPath('result.structuredContent.vps.0.id', $vps->id);

        $this->mcpTool($ops, 'node_release_retire', [...$target, 'idempotency_key' => 'referenced'])->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'conflict');
        $vps->forceFill(['node_release_id' => null])->save();
        $this->mcpTool($ops, 'node_release_retire', [...$target, 'idempotency_key' => 'retire'])->assertOk()
            ->assertJsonPath('result.structuredContent.is_active', false);
        $this->assertFalse($release->fresh()->is_active);
    }

    public function test_github_sync_shares_the_web_cooldown_and_reuses_the_original_call(): void
    {
        $admin = User::factory()->admin()->create();
        [$ops] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE, AdminMcpToken::OPERATIONS]);
        $names = array_keys(NodeRelease::ARTIFACTS);
        $sums = implode("\n", array_map(fn (string $name) => str_repeat('a', 64).'  '.$name, $names));
        Http::preventStrayRequests();
        Http::fake([
            NodeRelease::githubApiUrl().'*' => Http::response([[
                'tag_name' => 'node-v0.19.2', 'assets' => array_map(fn ($name): array => ['name' => $name], [...$names, 'SHA256SUMS']),
            ]]),
            NodeRelease::githubDownloadBase('0.19.2').'/SHA256SUMS' => Http::response($sums),
        ]);

        $args = ['idempotency_key' => 'sync'];
        $sync = $this->mcpTool($ops, 'node_release_sync', $args)->assertOk()->assertJsonPath('result.structuredContent.imported_count', 1);
        $this->mcpTool($ops, 'node_release_sync', $args)->assertOk()
            ->assertJsonPath('result.structuredContent.call_id', $sync->json('result.structuredContent.call_id'));
        $this->signIn($admin)->post(route('releases.sync'))->assertSessionHasErrors('github_sync');
        $this->mcpTool($ops, 'node_release_sync', ['idempotency_key' => 'next-sync'])->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'rate_limited');
        Http::assertSentCount(2);
        $this->assertSame('0.19.2', NodeRelease::sole()->version);
    }
}
