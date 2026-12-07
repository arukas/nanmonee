<?php

namespace Tests\Feature;

use App\Models\AdminMcpToken;
use App\Models\TelegramBindingTicket;
use App\Models\TelegramSetting;
use App\Models\User;
use App\Services\Telegram\TelegramBindingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\AdminMcpClient;
use Tests\TestCase;

class AdminMcpTelegramTest extends TestCase
{
    use AdminMcpClient;
    use RefreshDatabase;

    private const BOT_TOKEN = '123456:private-mcp-telegram-test';
    private const CHAT_ID = -1000000012500;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'admin-mcp.enabled' => true,
            'telegram.enabled' => true,
            'telegram.bot_token' => self::BOT_TOKEN,
            'telegram.group_id' => null,
        ]);
        Http::preventStrayRequests();
    }

    public function test_site_tools_share_bot_rules_and_deduplicate_external_requests(): void
    {
        Http::fake([
            '*/getMe' => Http::response(['ok' => true, 'result' => ['id' => 123456, 'username' => 'ExampleTestBot', 'first_name' => '测试 Bot']]),
            '*/getChat' => Http::response(['ok' => true, 'result' => ['id' => self::CHAT_ID, 'type' => 'supergroup', 'title' => '测试群']]),
            '*/getChatMember' => Http::response(['ok' => true, 'result' => ['status' => 'administrator', 'can_post_messages' => true]]),
            '*/setWebhook' => Http::response(['ok' => true, 'result' => true]),
            '*/deleteWebhook' => Http::response(['ok' => true, 'result' => true]),
            '*/getWebhookInfo' => Http::response(['ok' => true, 'result' => ['url' => 'https://test.example.invalid/'.self::BOT_TOKEN, 'last_error_message' => self::BOT_TOKEN]]),
        ]);
        $admin = User::factory()->admin()->create();
        [$read] = $this->issueMcpToken($admin);
        [$token] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE]);
        $this->mcpTool($read, 'telegram_diagnostics', ['idempotency_key' => 'denied'])->assertBadRequest();
        $this->mcpTool($token, 'telegram_import', ['idempotency_key' => 'import'])->assertOk()->assertJsonPath('result.isError', false);
        $this->mcpTool($token, 'telegram_token_replace', ['token' => self::BOT_TOKEN, 'idempotency_key' => 'replace'])
            ->assertOk()->assertJsonPath('result.isError', false)->assertDontSee(self::BOT_TOKEN);
        $this->mcpTool($token, 'telegram_status_set', ['enabled' => true, 'idempotency_key' => 'enable'])
            ->assertOk()->assertJsonPath('result.isError', false);
        $this->mcpTool($token, 'telegram_schedule_set', ['daily_report_time' => '23:10', 'idempotency_key' => 'schedule'])
            ->assertOk()->assertJsonPath('result.isError', false);
        $registered = $this->mcpTool($token, 'telegram_webhook_register', ['idempotency_key' => 'webhook'])->assertOk()
            ->assertJsonPath('result.isError', false);
        $this->mcpTool($token, 'telegram_webhook_register', ['idempotency_key' => 'webhook'])->assertOk()
            ->assertJsonPath('result.structuredContent.call_id', $registered->json('result.structuredContent.call_id'));
        $this->assertCount(1, Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/setWebhook')));
        $this->mcpTool($token, 'telegram_diagnostics', ['idempotency_key' => 'diagnose'])->assertOk()
            ->assertJsonPath('result.structuredContent.has_webhook_error', true)->assertDontSee(self::BOT_TOKEN);
        $this->mcpTool($token, 'telegram_webhook_delete', ['idempotency_key' => 'clear-hook'])->assertOk()
            ->assertJsonPath('result.isError', false);

        $id = $this->mcpTool($token, 'telegram_chat_add', ['query' => (string) self::CHAT_ID, 'idempotency_key' => 'add'])
            ->assertOk()->assertJsonPath('result.isError', false)->json('result.structuredContent.candidate_id');
        $this->mcpTool($token, 'telegram_chat_refresh', ['candidate_id' => $id, 'idempotency_key' => 'refresh'])
            ->assertOk()->assertJsonPath('result.structuredContent.candidate_id', $id);
        $this->mcpTool($token, 'telegram_chat_select', ['candidate_id' => $id, 'idempotency_key' => 'select'])
            ->assertOk()->assertJsonPath('result.structuredContent.candidate_id', $id);
        $this->mcpTool($read, 'telegram_settings_get')->assertOk()
            ->assertJsonPath('result.structuredContent.selected_chat_id', (string) self::CHAT_ID)
            ->assertJsonPath('result.structuredContent.daily_report_time', '23:10')->assertDontSee(self::BOT_TOKEN);
        $this->mcpTool($read, 'telegram_chats_list')->assertOk()->assertJsonPath('result.structuredContent.rows.0.id', $id);
        $this->mcpTool($token, 'telegram_target_clear', ['idempotency_key' => 'clear-target'])->assertOk()
            ->assertJsonPath('result.isError', false);
        $this->assertNull(TelegramSetting::current()->announcement_chat_id);
        $this->assertStringNotContainsString(self::BOT_TOKEN, DB::table('admin_mcp_calls')->get()->toJson());
    }

    public function test_ambiguous_remote_timeout_records_the_request_and_does_not_resend(): void
    {
        TelegramSetting::current()->forceFill([
            'token' => self::BOT_TOKEN, 'bot_id' => 123456, 'bot_username' => 'ExampleTestBot', 'verified_at' => now(),
        ])->save();
        $requests = 0;
        Http::fake(function () use (&$requests) {
            $requests++;

            throw new \Illuminate\Http\Client\ConnectionException('request may have reached Telegram');
        });
        [$token] = $this->issueMcpToken(User::factory()->admin()->create(), [AdminMcpToken::MANAGE]);

        $first = $this->mcpTool($token, 'telegram_webhook_register', ['idempotency_key' => 'dropped'])->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'unknown');
        $id = $first->json('result.structuredContent.call_id');
        $this->mcpTool($token, 'telegram_webhook_register', ['idempotency_key' => 'dropped'])->assertOk()
            ->assertJsonPath('result.structuredContent.call_id', $id);
        $this->mcpTool($token, 'mcp_call_get', ['call_id' => $id])->assertOk()
            ->assertJsonPath('result.structuredContent.call.result_code', 'unknown');
        $this->assertSame(1, $requests);
    }

    public function test_self_binding_uses_short_lived_attachment_and_requires_private_telegram_authorization(): void
    {
        TelegramSetting::current()->forceFill([
            'token' => self::BOT_TOKEN, 'bot_id' => 123456, 'bot_username' => 'ExampleTestBot',
            'verified_at' => now(), 'is_enabled' => true,
        ])->save();
        $admin = User::factory()->admin()->create();
        [$token] = $this->issueMcpToken($admin, [AdminMcpToken::MANAGE, AdminMcpToken::SENSITIVE]);
        config(['telegram.enabled' => false]);
        $this->mcpTool($token, 'telegram_ticket_issue', ['idempotency_key' => 'switch-off'], secure: true)->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'not_ready');
        $this->assertDatabaseCount('telegram_binding_tickets', 0);
        Http::assertNothingSent();

        config(['telegram.enabled' => true]);
        $ticket = $this->mcpTool($token, 'telegram_ticket_issue', ['idempotency_key' => 'ticket'], secure: true)->assertOk()
            ->assertJsonPath('result.isError', false)->json('result.structuredContent');
        $args = ['ticket_id' => $ticket['ticket_id'], 'idempotency_key' => 'unscanned'];
        $this->mcpTool($token, 'telegram_binding_confirm', $args)->assertOk()->assertJsonPath('result.structuredContent.code', 'not_ready');
        $this->mcpTool($token, 'telegram_binding_get')->assertOk()
            ->assertJsonPath('result.structuredContent.ticket.ticket_id', $ticket['ticket_id']);
        $secret = $this->mcpTool($token, 'attachment_get', ['uri' => $ticket['attachment']['uri']], secure: true)->assertOk()
            ->json('result.structuredContent.contents');
        $this->assertStringStartsWith('/start ', $secret);
        $telegram = 7654321;
        $this->assertSame('scanned', app(TelegramBindingService::class)->scan(substr($secret, 7), $telegram, $telegram)['code']);
        $this->mcpTool($token, 'telegram_ticket_get', ['ticket_id' => $ticket['ticket_id']])->assertOk()
            ->assertJsonPath('result.structuredContent.scanned', true);
        $this->mcpTool($token, 'attachment_get', ['uri' => $ticket['attachment']['uri']], secure: true)->assertOk()
            ->assertJsonPath('result.structuredContent.code', 'not_found');
        $this->mcpTool($token, 'telegram_binding_confirm', [...$args, 'idempotency_key' => 'confirm'])->assertOk()
            ->assertJsonPath('result.structuredContent.binding.daily_enabled', true);
        $this->mcpTool($token, 'telegram_binding_preferences_set', ['daily' => false, 'announcement' => true, 'idempotency_key' => 'preferences'])
            ->assertOk()->assertJsonPath('result.structuredContent.daily_enabled', false);
        $this->mcpTool($token, 'telegram_binding_unbind', ['idempotency_key' => 'unbind'])->assertOk()
            ->assertJsonPath('result.structuredContent.unbound', true);
        $open = $this->mcpTool($token, 'telegram_ticket_issue', ['idempotency_key' => 'another-ticket'], secure: true)->assertOk()
            ->assertJsonPath('result.isError', false)->json('result.structuredContent.ticket_id');
        $this->mcpTool($token, 'telegram_ticket_cancel', ['idempotency_key' => 'cancel'])->assertOk()
            ->assertJsonPath('result.structuredContent.cancelled', 1);
        $this->assertDatabaseMissing('telegram_binding_tickets', ['id' => $open]);
        $this->assertSame($admin->id, TelegramBindingTicket::findOrFail($ticket['ticket_id'])->user_id);
        $this->assertStringNotContainsString(substr($secret, 7), DB::table('admin_mcp_calls')->get()->toJson());
        $this->mcpTool($token, 'telegram_deliveries_list')->assertOk()->assertJsonPath('result.structuredContent.rows', []);
    }
}
