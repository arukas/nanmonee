<?php

namespace Tests\Feature;

use App\Models\AdminMcpToken;
use App\Models\ProbeResult;
use App\Models\SiteOutboundSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AdminMcpClient;
use Tests\TestCase;

class AdminMcpInfrastructureTest extends TestCase
{
    use AdminMcpClient;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin-mcp.enabled' => true]);
    }

    public function test_rule_sets_and_global_rules_protect_references_and_replay_deletion(): void
    {
        $admin = User::factory()->admin()->create();
        [$token] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);
        $input = ['tag' => 'test-admin-mcp', 'url' => 'https://example.test/rules.srs', 'is_active' => true, 'idempotency_key' => 'new-rules'];
        $id = $this->mcpTool($token, 'rule_set_create', $input)->assertOk()
            ->assertJsonPath('result.isError', false)->json('result.structuredContent.rule_set_id');
        $this->mcpTool($token, 'rule_set_get', ['rule_set_id' => $id])->assertOk()
            ->assertJsonPath('result.structuredContent.url', $input['url']);
        $this->mcpTool($token, 'rule_sets_list')->assertOk()->assertJsonPath('result.structuredContent.rows.0.tag', $input['tag']);
        $this->mcpTool($token, 'site_outbound_rules_update', [
            'outbound_rules' => '[{"action":"reject","rule_set":"test-admin-mcp"}]', 'idempotency_key' => 'reference',
        ])->assertOk()->assertJsonPath('result.isError', false);
        $this->mcpTool($token, 'site_outbound_rules_get')->assertOk()
            ->assertJsonPath('result.structuredContent.outbound_rules', SiteOutboundSetting::findOrFail(1)->outbound_rules);
        $this->mcpTool($token, 'rule_set_update', [
            ...$input, 'rule_set_id' => $id, 'is_active' => false, 'idempotency_key' => 'blocked',
        ])->assertOk()->assertJsonPath('result.structuredContent.code', 'conflict');
        $this->mcpTool($token, 'rule_set_delete', ['rule_set_id' => $id, 'idempotency_key' => 'blocked-delete'])
            ->assertOk()->assertJsonPath('result.structuredContent.code', 'conflict');

        $this->mcpTool($token, 'site_outbound_rules_update', ['outbound_rules' => null, 'idempotency_key' => 'clear-global'])
            ->assertOk()->assertJsonPath('result.isError', false);
        $this->mcpTool($token, 'rule_set_update', [
            ...$input, 'rule_set_id' => $id, 'tag' => 'renamed-rules', 'is_active' => false, 'idempotency_key' => 'rename-disable',
        ])->assertOk()->assertJsonPath('result.isError', false);
        $delete = ['rule_set_id' => $id, 'idempotency_key' => 'delete'];
        $first = $this->mcpTool($token, 'rule_set_delete', $delete)->assertOk()->assertJsonPath('result.isError', false);
        $this->mcpTool($token, 'rule_set_delete', $delete)->assertOk()
            ->assertJsonPath('result.structuredContent.call_id', $first->json('result.structuredContent.call_id'));
        $this->assertDatabaseMissing('outbound_rule_sets', ['id' => $id]);
        $this->assertDatabaseHas('site_outbound_setting_operations', ['actor_id' => $admin->id, 'action' => 'updated']);
    }

    public function test_probe_tools_share_target_rules_ordering_and_latest_samples_with_the_web(): void
    {
        [$token] = $this->issueMcpToken(User::factory()->admin()->create(), [AdminMcpToken::MANAGE]);
        $node = $this->makeNode(['is_active' => true]);
        $input = [
            'name' => '探针线路', 'type' => 'https', 'target' => 'Example.Test:443',
            'is_active' => true, 'sort_order' => 2, 'idempotency_key' => 'target',
        ];
        $id = $this->mcpTool($token, 'probe_target_create', $input)->assertOk()
            ->assertJsonPath('result.isError', false)->json('result.structuredContent.probe_target_id');
        $this->mcpTool($token, 'probe_target_create', [...$input, 'idempotency_key' => 'duplicate'])->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'validation_failed');
        $this->mcpTool($token, 'probe_target_update', [
            ...$input, 'probe_target_id' => $id, 'sort_order' => 1, 'idempotency_key' => 'sorted',
        ])->assertOk()->assertJsonPath('result.isError', false);
        $this->mcpTool($token, 'probe_target_get', ['probe_target_id' => $id])->assertOk()
            ->assertJsonPath('result.structuredContent.target', 'example.test:443')
            ->assertJsonPath('result.structuredContent.sort_order', 1);
        $this->mcpTool($token, 'probe_targets_list')->assertOk()->assertJsonPath('result.structuredContent.rows.0.id', $id);
        ProbeResult::create(['node_id' => $node->id, 'probe_target_id' => $id, 'latency_ms' => 86, 'sampled_at' => now()]);
        $this->get(route('probes.index'))->assertOk()->assertSee('86 ms');
        $this->mcpTool($token, 'probe_matrix_get')->assertOk()
            ->assertJsonPath('result.structuredContent.samples.0.latency_ms', 86)
            ->assertJsonPath('result.structuredContent.nodes.rows.0.id', $node->id);
        $this->mcpTool($token, 'probe_target_delete', ['probe_target_id' => $id, 'idempotency_key' => 'delete-target'])
            ->assertOk()->assertJsonPath('result.isError', false);
        $this->assertDatabaseMissing('probe_results', ['probe_target_id' => $id]);
    }
}
