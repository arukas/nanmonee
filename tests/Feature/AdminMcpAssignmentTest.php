<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\AdminMcpCall;
use App\Models\AdminMcpToken;
use App\Models\Plan;
use App\Models\SiteResetSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Support\AdminMcpClient;
use Tests\TestCase;

class AdminMcpAssignmentTest extends TestCase
{
    use AdminMcpClient;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin-mcp.enabled' => true]);
    }

    public function test_scopes_filter_discovery_and_prevent_direct_write_calls(): void
    {
        $admin = User::factory()->admin()->create();
        [$read, $readToken] = $this->issueMcpToken($admin);
        [$write] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);
        $list = collect($this->mcp('tools/list', $read)->assertOk()->json('result.tools'))->pluck('name');
        $this->assertTrue($list->contains('member_assignment_get'));
        $this->assertFalse($list->contains('member_plan_assign'));
        $this->mcpTool($read, 'member_plan_assign', $this->input($admin, $this->plan()))
            ->assertBadRequest()->assertJsonPath('error.code', -32602);
        $this->assertFalse(AdminMcpCall::query()->where('admin_mcp_token_id', $readToken->id)->where('tool', 'member_plan_assign')->exists());

        $writes = collect($this->mcp('tools/list', $write)->assertOk()->json('result.tools'))->keyBy('name');
        $this->assertFalse($writes['member_plan_assign']['annotations']['readOnlyHint']);
        $this->assertContains('idempotency_key', $writes['member_plan_assign']['inputSchema']['required']);
        $this->mcpTool($write, 'member_plan_assign', $this->input($admin, $this->plan()))->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'forbidden');
        $this->assertDatabaseCount('member_assignments', 0);
    }

    public function test_web_and_mcp_use_the_same_assignment_and_validation_and_preserve_audit(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $webMember = User::factory()->create();
        $plan = $this->plan();
        $other = $this->plan(20);
        [$bearer] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);
        $input = $this->input($member, $plan);

        $this->put(route('members.assignment.update', $webMember), $input)->assertRedirect();
        $this->mcpTool($bearer, 'member_plan_assign', $input)->assertOk()
            ->assertJsonPath('result.isError', false)
            ->assertJsonPath('result.structuredContent.previous_plan_id', null)
            ->assertJsonPath('result.structuredContent.plan_id', $plan->id);

        $keys = ['plan_id', 'expires_at', 'upload_bytes', 'download_bytes'];
        $this->assertEquals($webMember->assignment->only($keys), $member->assignment->only($keys));

        $this->mcpTool($bearer, 'member_plan_assign', $this->input($member, $other, 'change-without-intent'))->assertOk()
            ->assertJsonPath('result.structuredContent.fields', ['usage_handling']);
        $this->mcpTool($bearer, 'member_plan_assign', [
            ...$this->input($member, $other, 'timezone-conflict'), 'business_timezone' => 'UTC',
        ])->assertOk()->assertJsonPath('result.structuredContent.fields', ['business_timezone']);
        $member->assignment->forceFill(['upload_bytes' => 91])->save();
        $switched = $this->mcpTool($bearer, 'member_plan_assign', [
            ...$this->input($member, $other, 'change-keep'), 'usage_handling' => 'keep',
        ])->assertOk()->assertJsonPath('result.structuredContent.previous_plan_id', $plan->id)
            ->assertJsonPath('result.structuredContent.usage_reset', false);
        $this->assertDatabaseHas('member_assignment_operations', [
            'id' => $switched->json('result.structuredContent.operation_id'),
            'actor_id' => $admin->id,
            'action' => 'updated',
        ]);
        $this->assertSame(91, $member->assignment->refresh()->upload_bytes);

        $other->forceFill(['is_active' => false])->save();
        $available = collect($this->mcpTool($bearer, 'member_assignment_get', ['member_id' => $member->id])
            ->assertOk()->assertJsonPath('result.structuredContent.assignment.plan_id', $other->id)
            ->json('result.structuredContent.selectable_plans'));
        $this->assertTrue($available->contains('id', $other->id));
        $this->mcpTool($bearer, 'member_assignment_revoke', [
            'member_id' => $member->id, 'idempotency_key' => 'revoke',
        ])->assertOk()->assertJsonPath('result.isError', false);
        $this->assertNotNull($member->assignment->refresh()->revoked_at);
        $this->assertSame(91, $member->assignment->upload_bytes);
    }

    public function test_replay_uses_the_original_call_and_cannot_reset_new_usage(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->create();
        $plan = $this->plan();
        [$bearer, $token] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);
        $this->mcpTool($bearer, 'member_plan_assign', $this->input($member, $plan))->assertOk()
            ->assertJsonPath('result.isError', false);
        $assignment = $member->assignment;
        $assignment->forceFill(['upload_bytes' => 12, 'download_bytes' => 37])->save();
        $input = ['member_id' => $member->id, 'confirm_reset' => true, 'idempotency_key' => 'reset-first'];
        $first = $this->mcpTool($bearer, 'member_usage_reset', $input)->assertOk()->assertJsonPath('result.isError', false);
        $id = $first->json('result.structuredContent.call_id');
        $this->assertSame(0, $assignment->refresh()->upload_bytes);

        $assignment->forceFill(['upload_bytes' => 39])->save();
        $replay = $this->mcpTool($bearer, 'member_usage_reset', array_reverse($input, true))->assertOk();
        $this->assertSame($first->json('result.structuredContent'), $replay->json('result.structuredContent'));
        $this->assertSame(39, $assignment->refresh()->upload_bytes);
        $this->mcpTool($bearer, 'member_usage_reset', [...$input, 'confirm_reset' => false])->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'conflict');
        $this->mcpTool($bearer, 'member_assignment_revoke', $input)->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'conflict');
        $this->assertNull($assignment->refresh()->revoked_at);
        $this->assertDatabaseCount('member_assignment_operations', 2);
        $this->assertSame(1, AdminMcpCall::query()->where('idempotency_key_hash', hash('sha256', 'reset-first'))->count());

        $this->delete(route('settings.mcp.destroy', $token->id))->assertRedirect();
        [$another] = $this->issueMcpToken($admin);
        $this->mcpTool($another, 'mcp_call_get', ['call_id' => $id])->assertOk()
            ->assertJsonPath('result.structuredContent.call.result_code', 'ok')
            ->assertJsonPath('result.structuredContent.call.result.operation_id', $first->json('result.structuredContent.operation_id'))
            ->assertDontSee('reset-first');
        [$otherAdmin] = $this->issueMcpToken(User::factory()->admin()->create());
        $this->mcpTool($otherAdmin, 'mcp_call_get', ['call_id' => $id])->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'not_found');
    }

    public function test_call_storage_failure_rolls_back_the_assignment_and_its_audit(): void
    {
        $member = User::factory()->create();
        [$token] = $this->issueMcpToken(User::factory()->admin()->create(), [AdminMcpToken::MANAGE]);
        AdminMcpCall::updating(fn () => throw new RuntimeException('unexpected error with private input'));

        $this->mcpTool($token, 'member_plan_assign', $this->input($member, $this->plan()))->assertOk()
            ->assertDontSee('private input')->assertJsonPath('result.structuredContent.code', 'failed');
        $this->assertDatabaseCount('member_assignments', 0);
        $this->assertDatabaseCount('member_assignment_operations', 0);
        $this->assertDatabaseMissing('admin_mcp_calls', ['result_code' => 'processing']);
    }

    private function plan(int $quota = 10): Plan
    {
        return Plan::create(['name' => fake()->unique()->word(), 'quota_gib' => $quota, 'reset_mode' => ResetMode::Never, 'is_active' => true]);
    }

    private function input(User $member, Plan $plan, string $key = 'assign-first'): array
    {
        return [
            'member_id' => $member->id,
            'plan_id' => $plan->id,
            'expires_at' => '2027-02-12T09:00',
            'business_timezone' => SiteResetSetting::findOrFail(1)->business_timezone,
            'idempotency_key' => $key,
        ];
    }
}
