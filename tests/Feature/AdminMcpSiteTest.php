<?php

namespace Tests\Feature;

use App\Models\AdminMcpToken;
use App\Models\Announcement;
use App\Models\User;
use App\Subscriptions\SubscriptionFormat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AdminMcpClient;
use Tests\TestCase;

class AdminMcpSiteTest extends TestCase
{
    use AdminMcpClient;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['admin-mcp.enabled' => true]);
    }

    public function test_site_timezone_and_default_cycle_use_the_web_setting_and_audit(): void
    {
        $admin = User::factory()->admin()->create();
        [$token] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);
        $this->mcpTool($token, 'site_reset_get')->assertOk()
            ->assertJsonPath('result.structuredContent.business_timezone', 'Asia/Singapore');
        $changed = $this->mcpTool($token, 'site_reset_update', [
            'business_timezone' => 'Asia/Tokyo', 'default_reset_mode' => 'never', 'idempotency_key' => 'setting',
        ])->assertOk()->assertJsonPath('result.isError', false);
        $this->assertDatabaseHas('site_reset_setting_operations', [
            'id' => $changed->json('result.structuredContent.operation_id'), 'actor_id' => $admin->id,
        ]);
        $this->get(route('settings.reset.edit'))->assertOk()
            ->assertViewHas('setting', fn ($setting): bool => $setting->business_timezone === 'Asia/Tokyo' && $setting->default_reset_mode->value === 'never');
    }

    public function test_all_subscription_templates_share_web_validation_and_can_be_restored(): void
    {
        [$token] = $this->issueMcpToken(User::factory()->admin()->create(), [AdminMcpToken::MANAGE]);
        $this->mcpTool($token, 'subscription_templates_list')->assertOk()->assertJsonCount(4, 'result.structuredContent.formats')
            ->assertJsonFragment(['format' => 'shadowrocket']);

        foreach (SubscriptionFormat::templateCases() as $format) {
            $formatInput = ['format' => $format->value];
            $this->mcpTool($token, 'subscription_template_save', [
                ...$formatInput, 'body' => '{{nodes}}', 'idempotency_key' => 'invalid-'.$format->value,
            ], secure: true)->assertOk()->assertJsonPath('result.structuredContent.fields', ['body']);
            $this->mcpTool($token, 'subscription_template_save', [
                ...$formatInput, 'body' => $format->defaultTemplate(), 'idempotency_key' => 'valid-'.$format->value,
            ], secure: true)->assertOk()->assertJsonPath('result.structuredContent.overridden', true);
            $web = $this->get('https://localhost/settings/subscription-templates/'.$format->value)->assertOk();
            $this->mcpTool($token, 'subscription_template_get', $formatInput, secure: true)->assertOk()
                ->assertJsonPath('result.structuredContent.body', $web->viewData('body'));
            $this->mcpTool($token, 'subscription_template_reset', [
                ...$formatInput, 'idempotency_key' => 'reset-'.$format->value,
            ], secure: true)->assertOk()->assertJsonPath('result.structuredContent.overridden', false);
        }
        $this->mcpTool($token, 'subscription_template_get', ['format' => 'v2rayn'], secure: true)->assertOk()
            ->assertJsonPath('result.structuredContent.fields', ['format']);

        $this->assertDatabaseCount('subscription_templates', 0);
    }

    public function test_announcement_draft_edit_publish_and_withdraw_share_web_records(): void
    {
        $admin = User::factory()->admin()->create();
        [$token] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);
        $draft = $this->mcpTool($token, 'announcement_create', [
            'title' => ' 测试公告 ', 'body' => '公告正文', 'idempotency_key' => 'draft',
        ])->assertOk()->assertJsonPath('result.structuredContent.is_published', false);
        $id = $draft->json('result.structuredContent.announcement_id');
        $this->assertSame('测试公告', Announcement::findOrFail($id)->title);
        $this->mcpTool($token, 'announcement_update', [
            'announcement_id' => $id, 'title' => '更新后的公告', 'body' => '公告新正文', 'idempotency_key' => 'edit-draft',
        ])->assertOk()->assertJsonPath('result.isError', false);
        $this->mcpTool($token, 'announcement_get', ['announcement_id' => $id])->assertOk()
            ->assertJsonPath('result.structuredContent.body', '公告新正文');
        $this->mcpTool($token, 'announcement_publication_set', [
            'announcement_id' => $id, 'is_published' => true, 'push_target' => true, 'idempotency_key' => 'invalid-target',
        ])->assertOk()->assertJsonPath('result.structuredContent.fields', ['push_target']);
        $publication = ['announcement_id' => $id, 'is_published' => true, 'idempotency_key' => 'publish'];
        $published = $this->mcpTool($token, 'announcement_publication_set', $publication)->assertOk()
            ->assertJsonPath('result.structuredContent.is_published', true);
        $this->mcpTool($token, 'announcements_list')->assertOk()->assertJsonPath('result.structuredContent.rows.0.is_published', true);
        $this->mcpTool($token, 'announcement_publication_set', [
            ...$publication, 'is_published' => false, 'idempotency_key' => 'withdraw',
        ])->assertOk()->assertJsonPath('result.structuredContent.is_published', false);
        $this->mcpTool($token, 'announcement_publication_set', $publication)->assertOk()
            ->assertJsonPath('result.structuredContent.call_id', $published->json('result.structuredContent.call_id'));
        $this->assertFalse(Announcement::findOrFail($id)->is_published);
        $this->mcpTool($token, 'operations_list', ['type' => 'announcement', 'object_id' => $id, 'action' => 'published'])
            ->assertOk()->assertJsonPath('result.structuredContent.rows.0.actor_id', $admin->id)
            ->assertJsonPath('result.structuredContent.rows.0.action', 'published')
            ->assertDontSee('公告新正文');
    }

    public function test_audit_surfaces_omit_failure_payload_and_client_secrets_and_filter_own_calls(): void
    {
        $member = User::factory()->create();
        $hidden = 'private-test-secret';
        DB::table('failed_jobs')->insert([
            'uuid' => (string) Str::uuid(), 'queue' => $hidden, 'connection' => $hidden,
            'payload' => $hidden, 'exception' => $hidden, 'failed_at' => now(),
        ]);
        DB::table('subscription_request_logs')->insert([
            'user_id' => $member->id, 'is_legacy' => true, 'format' => 'qx',
            'ip_address' => '127.0.0.1', 'user_agent' => $hidden, 'status' => 200, 'requested_at' => now(),
        ]);
        $admin = User::factory()->admin()->create();
        [$bearer, $token] = $this->issueMcpToken($admin);
        $this->mcpTool($bearer, 'task_failures_list', ['type' => 'queue'])->assertOk()
            ->assertJsonPath('result.structuredContent.rows.0.type', 'queue')->assertDontSee($hidden);
        $this->mcpTool($bearer, 'task_failures_list', ['object_id' => $member->id])->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'validation_failed');
        $this->mcpTool($bearer, 'subscription_requests_list', ['member' => $member->id], secure: true)->assertOk()
            ->assertJsonPath('result.structuredContent.rows.0.status', 200)->assertDontSee($hidden);
        $this->mcpTool($bearer, 'mcp_calls_list', ['source' => 'web', 'token_id' => $token->id])->assertOk()
            ->assertJsonPath('result.structuredContent.rows.0.tool', 'token_issue')->assertDontSee($bearer);
        [$other] = $this->issueMcpToken(User::factory()->admin()->create());
        $this->mcpTool($other, 'mcp_calls_list', ['token_id' => $token->id])->assertOk()
            ->assertJsonPath('result.structuredContent.rows', []);
    }
}
