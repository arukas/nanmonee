<?php

namespace Tests\Feature;

use App\Models\AdminMcpToken;
use App\Models\Plan;
use App\Models\TrafficDailyUsage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\AdminMcpClient;
use Tests\TestCase;

class AdminMcpPlanTest extends TestCase
{
    use AdminMcpClient;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin-mcp.enabled' => true]);
    }

    public function test_plan_and_group_tools_share_web_rules_and_keep_existing_disabled_bindings(): void
    {
        $admin = User::factory()->admin()->create();
        [$token] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);
        $group = $this->mcpTool($token, 'access_group_create', ['name' => '家庭组', 'idempotency_key' => 'group'])->assertOk()
            ->assertJsonPath('result.isError', false)->json('result.structuredContent.access_group_id');
        $this->mcpTool($token, 'plan_options')->assertOk()->assertJsonPath('result.structuredContent.access_groups.0.id', $group);
        $input = [
            'name' => '家庭套餐', 'quota_unlimited' => false, 'quota_gib' => 2147483647, 'reset_mode' => 'never',
            'access_group_ids' => [$group], 'idempotency_key' => 'plan',
        ];
        $plan = $this->mcpTool($token, 'plan_create', $input)->assertOk()
            ->assertJsonPath('result.isError', false)->json('result.structuredContent.plan_id');
        $this->mcpTool($token, 'access_group_update', [
            'access_group_id' => $group, 'name' => '改名家庭组', 'idempotency_key' => 'rename',
        ])->assertOk()->assertJsonPath('result.isError', false);
        $this->mcpTool($token, 'access_group_status_set', [
            'access_group_id' => $group, 'is_active' => false, 'idempotency_key' => 'disable-group',
        ])->assertOk()->assertJsonPath('result.structuredContent.is_active', false);
        $this->mcpTool($token, 'access_groups_list')->assertOk()->assertJsonPath('result.structuredContent.access_groups.0.name', '改名家庭组');
        $this->mcpTool($token, 'access_group_get', ['access_group_id' => $group])->assertOk()
            ->assertJsonPath('result.structuredContent.is_active', false);

        $this->mcpTool($token, 'plan_create', [...$input, 'idempotency_key' => 'invalid-group'])->assertOk()
            ->assertJsonPath('result.structuredContent.fields', ['access_group_ids']);
        $this->mcpTool($token, 'plan_update', [...$input, 'plan_id' => $plan, 'idempotency_key' => 'retain-group', 'reset_mode' => 'monthly_first_day'])
            ->assertOk()->assertJsonPath('result.isError', false);
        $this->mcpTool($token, 'plan_get', ['plan_id' => $plan])->assertOk()
            ->assertJsonPath('result.structuredContent.plan.quota_bytes', '2305843008139952128')
            ->assertJsonPath('result.structuredContent.access_groups.0.id', $group);
        $this->mcpTool($token, 'plan_status_set', ['plan_id' => $plan, 'is_active' => false, 'idempotency_key' => 'disable-plan'])
            ->assertOk()->assertJsonPath('result.structuredContent.is_active', false);
        $this->mcpTool($token, 'plans_list')->assertOk()->assertJsonPath('result.structuredContent.plans.0.id', $plan);
        $this->get(route('plans.edit', $plan))->assertOk()->assertViewHas('plan', fn (Plan $value): bool => $value->id === $plan && ! $value->is_active);
        $this->assertDatabaseHas('plan_operations', ['plan_id' => $plan, 'actor_id' => $admin->id, 'action' => 'disabled']);
        $this->assertDatabaseCount('plans', 1);
    }

    public function test_history_matches_web_filters_and_preserves_totals_beyond_64_bits(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $node = $this->makeNode();
        TrafficDailyUsage::create([
            'user_id' => $member->id, 'node_id' => $node->id, 'usage_date' => '2026-12-05',
            'upload_bytes' => PHP_INT_MAX, 'download_bytes' => PHP_INT_MAX,
        ]);
        [$token] = $this->issueMcpToken($admin);
        $filters = ['range' => 'month', 'month' => '2026-12', 'user_id' => $member->id, 'node_id' => $node->id];
        $web = $this->get(route('traffic.history', $filters))->assertOk();
        $result = $this->mcpTool($token, 'traffic_history_get', $filters)->assertOk()
            ->assertJsonPath('result.structuredContent.totals.total_bytes', '18446744073709551614')
            ->assertJsonPath('result.structuredContent.totals', $web->viewData('totals'));
        foreach (['daily', 'members', 'nodes'] as $group) {
            $result->assertJsonPath('result.structuredContent.tables.'.$group.'.rows.0.total_bytes', '18446744073709551614');
        }
        $this->mcpTool($token, 'traffic_history_get', [...$filters, 'user_id' => $admin->id])->assertOk()
            ->assertJsonPath('result.structuredContent.fields', ['user_id']);
    }
}
