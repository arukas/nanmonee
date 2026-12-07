<?php

namespace Tests\Feature;

use App\Models\TelegramChat;
use App\Models\TelegramDelivery;
use App\Models\TelegramSetting;
use App\Models\User;
use App\Services\Telegram\TelegramDeliveryService;
use App\Services\Telegram\TelegramWebhookHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class TelegramChatTest extends TestCase
{
    use RefreshDatabase;

    private const int BOT_ID = 9000000001;

    private const int GROUP_ID = -1001111111111;

    private const int CHANNEL_ID = -1002222222222;

    private const int NO_POST_CHANNEL_ID = -1003333333333;

    private const int OUTSIDER_CHANNEL_ID = -1004444444444;

    private const int NEW_GROUP_ID = -1005555555555;

    private const string TOKEN = '9000000001:TEST-token';

    public function test_the_page_lists_the_environment_target_as_unverified(): void
    {
        $settings = $this->settings([
            'announcement_chat_id' => self::GROUP_ID,
            'announcement_chat_title' => '环境私密群',
            'announcement_chat_type' => 'supergroup',
        ]);

        $this->signIn(User::factory()->admin()->create())
            ->get(route('settings.telegram.edit'))
            ->assertOk()
            ->assertSee('公告目标')
            ->assertSee('环境私密群')
            ->assertSee('候选群组 / 频道')
            ->assertSee('<thead><tr><th scope="col">名称</th><th scope="col">类型</th><th scope="col">Chat ID</th><th scope="col">状态</th><th scope="col">操作</th></tr></thead>', false)
            ->assertSee('尚未核验');

        $this->assertDatabaseHas('telegram_chats', [
            'chat_id' => self::GROUP_ID,
            'source' => 'environment',
            'bot_status' => 'unknown',
        ]);
    }

    public function test_my_chat_member_discovers_a_candidate_without_selecting_it(): void
    {
        $settings = $this->settings();
        $this->fakeTelegram();

        $this->app->make(TelegramWebhookHandler::class)->handle(
            $this->membership(self::CHANNEL_ID, 'administrator', true),
            $settings,
        );

        $chat = TelegramChat::query()->where('chat_id', self::CHANNEL_ID)->firstOrFail();
        $this->assertSame('channel', $chat->type);
        $this->assertSame('administrator', $chat->bot_status);
        $this->assertTrue($chat->can_post_messages);
        $this->assertNull($settings->fresh()->announcement_chat_id);
    }

    public function test_membership_events_from_another_bot_are_ignored(): void
    {
        $settings = $this->settings();
        $update = $this->membership(self::CHANNEL_ID, 'administrator', true);
        $update['my_chat_member']['new_chat_member']['user']['id'] = self::BOT_ID + 1;

        $this->app->make(TelegramWebhookHandler::class)->handle($update, $settings);

        $this->assertDatabaseMissing('telegram_chats', ['chat_id' => self::CHANNEL_ID]);
    }

    public function test_demoting_the_selected_bot_clears_the_target_and_cancels_announcements(): void
    {
        $settings = $this->settings([
            'announcement_chat_id' => self::GROUP_ID,
            'announcement_chat_title' => '测试群',
            'announcement_chat_type' => 'supergroup',
        ]);
        TelegramChat::query()->create([
            'chat_id' => self::GROUP_ID, 'type' => 'supergroup', 'title' => '测试群',
            'bot_status' => 'administrator', 'source' => 'discovered',
        ]);
        $delivery = $this->pendingAnnouncement(self::GROUP_ID);

        $this->app->make(TelegramWebhookHandler::class)->handle(
            $this->membership(self::GROUP_ID, 'member'),
            $settings,
        );

        $fresh = $settings->fresh();
        $this->assertNull($fresh->announcement_chat_id);
        $this->assertSame($settings->version + 1, $fresh->version);
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $delivery->fresh()->status);
        $this->assertSame('target_unavailable', $delivery->fresh()->error_code);
    }

    public function test_discovery_does_not_enable_an_unselected_target(): void
    {
        $settings = $this->settings();

        $this->app->make(TelegramWebhookHandler::class)->handle(
            $this->membership(self::CHANNEL_ID, 'administrator', true),
            $settings,
        );

        $this->assertDatabaseHas('telegram_chats', ['chat_id' => self::CHANNEL_ID]);
        $this->assertNull($settings->fresh()->announcement_chat_id);
    }

    public function test_a_channel_can_be_added_manually_but_needs_explicit_selection(): void
    {
        $this->settings();
        $this->fakeTelegram();
        $admin = User::factory()->admin()->create();

        $this->signIn($admin)
            ->post(route('settings.telegram.chats.store'), ['query' => (string) self::CHANNEL_ID])
            ->assertRedirect(route('settings.telegram.edit'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', '已核验并加入候选，尚未启用。');

        $chat = TelegramChat::query()->where('chat_id', self::CHANNEL_ID)->firstOrFail();
        $this->assertSame('channel', $chat->type);
        $this->assertTrue($chat->can_post_messages);
        $this->assertNull(TelegramSetting::current()->announcement_chat_id);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/getChatMember')
            && $request['user_id'] === self::BOT_ID);
    }

    public function test_a_channel_without_post_permission_cannot_be_selected(): void
    {
        $this->settings();
        $this->fakeTelegram();
        $admin = User::factory()->admin()->create();

        $this->signIn($admin)
            ->post(route('settings.telegram.chats.store'), ['query' => (string) self::NO_POST_CHANNEL_ID])
            ->assertSessionHasErrors('telegram_target');

        $chat = TelegramChat::query()->where('chat_id', self::NO_POST_CHANNEL_ID)->firstOrFail();
        $this->assertFalse($chat->can_post_messages);
        $this->assertFalse($chat->isUsable());

        $this->put(route('settings.telegram.chats.select', $chat))
            ->assertRedirect(route('settings.telegram.edit'))
            ->assertSessionHasErrors('telegram_target');

        $this->assertNull(TelegramSetting::current()->announcement_chat_id);
    }

    public function test_a_group_admin_needs_no_can_post_messages_field(): void
    {
        $this->settings();
        $this->fakeTelegram();
        $admin = User::factory()->admin()->create();

        $this->signIn($admin)
            ->post(route('settings.telegram.chats.store'), ['query' => (string) self::GROUP_ID])
            ->assertSessionHasNoErrors();

        $chat = TelegramChat::query()->where('chat_id', self::GROUP_ID)->firstOrFail();
        $this->assertFalse($chat->can_post_messages);
        $this->assertTrue($chat->isUsable());

        $this->put(route('settings.telegram.chats.select', $chat))
            ->assertRedirect(route('settings.telegram.edit'))
            ->assertSessionHasNoErrors();

        $settings = TelegramSetting::current()->fresh();
        $this->assertSame(self::GROUP_ID, $settings->announcement_chat_id);
        $this->assertSame('测试群', $settings->announcement_chat_title);
        $this->assertSame('supergroup', $settings->announcement_chat_type);
    }

    public function test_selection_bumps_the_version_and_cancels_queued_announcements(): void
    {
        $settings = $this->settings();
        $this->fakeTelegram();
        $chat = TelegramChat::query()->create([
            'chat_id' => self::GROUP_ID, 'type' => 'supergroup', 'title' => '测试群',
            'bot_status' => 'administrator', 'source' => 'discovered',
        ]);
        $delivery = $this->pendingAnnouncement(self::GROUP_ID);
        $version = $settings->version;

        $this->signIn(User::factory()->admin()->create())
            ->put(route('settings.telegram.chats.select', $chat))
            ->assertSessionHasNoErrors();

        $fresh = $settings->fresh();
        $this->assertSame(self::GROUP_ID, $fresh->announcement_chat_id);
        $this->assertSame($version + 1, $fresh->version);
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $delivery->fresh()->status);
        $this->assertSame('target_changed', $delivery->fresh()->error_code);
    }

    public function test_an_old_announcement_is_not_retargeted_after_a_target_change(): void
    {
        $settings = $this->settings([
            'announcement_chat_id' => self::CHANNEL_ID,
            'announcement_chat_type' => 'channel',
        ]);
        $this->fakeTelegram();
        TelegramChat::query()->create([
            'chat_id' => self::CHANNEL_ID, 'type' => 'channel', 'title' => '测试频道',
            'bot_status' => 'administrator', 'can_post_messages' => true,
        ]);
        $delivery = $this->pendingAnnouncement(self::GROUP_ID);

        config(['telegram.enabled' => true]);

        $outcome = $this->app->make(TelegramDeliveryService::class)->send($delivery->id);

        $this->assertSame('cancelled', $outcome['outcome']);
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $delivery->fresh()->status);
        $this->assertSame('target_changed', $delivery->fresh()->error_code);
    }

    public function test_refreshing_a_demoted_target_clears_the_selection(): void
    {
        $this->settings([
            'announcement_chat_id' => self::GROUP_ID,
            'announcement_chat_type' => 'supergroup',
        ]);
        $this->fakeTelegram([self::GROUP_ID => ['status' => 'member']]);
        $chat = TelegramChat::query()->create([
            'chat_id' => self::GROUP_ID, 'type' => 'supergroup', 'title' => '测试群',
            'bot_status' => 'administrator', 'source' => 'discovered',
        ]);

        $this->signIn(User::factory()->admin()->create())
            ->post(route('settings.telegram.chats.refresh', $chat))
            ->assertRedirect(route('settings.telegram.edit'));

        $this->assertNull(TelegramSetting::current()->announcement_chat_id);
        $this->assertSame('member', $chat->fresh()->bot_status);
    }

    public function test_a_temporary_membership_check_failure_keeps_the_selected_target(): void
    {
        $settings = $this->settings([
            'announcement_chat_id' => self::GROUP_ID,
            'announcement_chat_type' => 'supergroup',
        ]);
        $chat = TelegramChat::query()->create([
            'chat_id' => self::GROUP_ID, 'type' => 'supergroup', 'title' => '测试群',
            'bot_status' => 'administrator', 'source' => 'discovered',
        ]);
        $delivery = $this->pendingAnnouncement(self::GROUP_ID);
        Http::fake(fn (Request $request) => match (basename((string) parse_url($request->url(), PHP_URL_PATH))) {
            'getChat' => Http::response(['ok' => true, 'result' => [
                'id' => self::GROUP_ID, 'type' => 'supergroup', 'title' => '测试群',
            ]]),
            'getChatMember' => Http::response(['ok' => false, 'error_code' => 503, 'description' => 'Unavailable'], 503),
        });

        $this->signIn(User::factory()->admin()->create())
            ->post(route('settings.telegram.chats.refresh', $chat))
            ->assertRedirect(route('settings.telegram.edit'))
            ->assertSessionHasErrors('telegram_target');

        $this->assertSame(self::GROUP_ID, $settings->fresh()->announcement_chat_id);
        $this->assertSame('administrator', $chat->fresh()->bot_status);
        $this->assertSame(TelegramDelivery::STATUS_PENDING, $delivery->fresh()->status);
    }

    public function test_an_older_membership_event_cannot_overwrite_a_newer_event(): void
    {
        $settings = $this->settings();
        $chat = TelegramChat::query()->create([
            'chat_id' => self::GROUP_ID, 'type' => 'supergroup', 'title' => '测试群',
            'bot_status' => 'member', 'source' => 'discovered', 'last_event_at' => now(),
        ]);
        $update = $this->membership(self::GROUP_ID, 'administrator');
        $update['my_chat_member']['date'] = now()->subMinute()->timestamp;

        $this->app->make(TelegramWebhookHandler::class)->handle($update, $settings);

        $this->assertSame('member', $chat->fresh()->bot_status);
        $this->assertSame(now()->timestamp, $chat->fresh()->last_event_at->timestamp);
    }

    public function test_an_older_membership_event_cannot_overwrite_a_newer_check(): void
    {
        $settings = $this->settings();
        $chat = TelegramChat::query()->create([
            'chat_id' => self::GROUP_ID, 'type' => 'supergroup', 'title' => '测试群',
            'bot_status' => 'administrator', 'source' => 'discovered',
            'last_checked_at' => now(),
        ]);
        $update = $this->membership(self::GROUP_ID, 'member');
        $update['my_chat_member']['date'] = now()->subMinute()->timestamp;

        $this->app->make(TelegramWebhookHandler::class)->handle($update, $settings);

        $this->assertSame('administrator', $chat->fresh()->bot_status);
    }

    public function test_a_group_upgrade_marks_the_old_candidate_and_clears_the_selection(): void
    {
        $settings = $this->settings([
            'announcement_chat_id' => self::GROUP_ID,
            'announcement_chat_type' => 'group',
        ]);
        $chat = TelegramChat::query()->create([
            'chat_id' => self::GROUP_ID, 'type' => 'group', 'title' => '普通群',
            'bot_status' => 'administrator', 'source' => 'discovered',
        ]);

        $this->app->make(TelegramWebhookHandler::class)->handle([
            'update_id' => 90,
            'message' => [
                'message_id' => 90,
                'chat' => ['id' => self::GROUP_ID, 'type' => 'group', 'title' => '普通群'],
                'migrate_to_chat_id' => self::NEW_GROUP_ID,
                'date' => now()->timestamp,
                'text' => '/help',
            ],
        ], $settings);

        $this->assertSame(self::NEW_GROUP_ID, $chat->fresh()->migrated_to_chat_id);
        $this->assertNull($settings->fresh()->announcement_chat_id);
        $this->assertDatabaseMissing('telegram_chats', ['chat_id' => self::NEW_GROUP_ID]);
    }

    public function test_a_bot_that_is_not_a_member_cannot_be_selected(): void
    {
        $this->settings();
        $this->fakeTelegram();
        $admin = User::factory()->admin()->create();

        $this->signIn($admin)
            ->post(route('settings.telegram.chats.store'), ['query' => (string) self::OUTSIDER_CHANNEL_ID])
            ->assertSessionHasErrors('telegram_target');

        $chat = TelegramChat::query()->where('chat_id', self::OUTSIDER_CHANNEL_ID)->firstOrFail();
        $this->assertSame('member', $chat->bot_status);
        $this->assertFalse($chat->isUsable());
    }

    public function test_manual_input_rejects_display_names_and_links(): void
    {
        $this->settings();
        $admin = User::factory()->admin()->create();

        $this->signIn($admin)
            ->post(route('settings.telegram.chats.store'), ['query' => 'https://t.me/example'])
            ->assertSessionHasErrors('query');

        $this->assertDatabaseCount('telegram_chats', 0);
    }

    public function test_only_admins_can_add_or_select_targets(): void
    {
        $this->settings();
        $member = User::factory()->create();
        $this->signIn($member);

        $this->post(route('settings.telegram.chats.store'), ['query' => (string) self::GROUP_ID])->assertForbidden();
        $this->delete(route('settings.telegram.target.clear'))->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function settings(array $overrides = []): TelegramSetting
    {
        $settings = TelegramSetting::current();
        $settings->forceFill(array_merge([
            'token' => self::TOKEN,
            'bot_id' => self::BOT_ID,
            'bot_username' => 'test_bot',
            'is_enabled' => true,
            'verified_at' => now(),
        ], $overrides))->save();

        return $settings->fresh();
    }

    private function membership(int $chatId, string $status, bool $canPost = false): array
    {
        $type = $chatId === self::GROUP_ID ? 'supergroup' : 'channel';

        return [
            'update_id' => 80,
            'my_chat_member' => [
                'chat' => ['id' => $chatId, 'type' => $type, 'title' => '测试目标'],
                'new_chat_member' => [
                    'user' => ['id' => self::BOT_ID, 'is_bot' => true],
                    'status' => $status,
                    'can_post_messages' => $canPost,
                ],
                'date' => now()->timestamp,
            ],
        ];
    }

    private function pendingAnnouncement(int $chatId): TelegramDelivery
    {
        $settings = TelegramSetting::current();

        return TelegramDelivery::query()->create([
            'bot_id' => $settings->bot_id,
            'kind' => TelegramDelivery::KIND_ANNOUNCEMENT,
            'dedupe_key' => 'announcement:test:'.$chatId,
            'chat_id' => $chatId,
            'setting_version' => $settings->version,
            'text' => '测试公告',
            'status' => TelegramDelivery::STATUS_PENDING,
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $memberOverrides
     */
    private function fakeTelegram(array $memberOverrides = []): void
    {
        $chats = [
            self::GROUP_ID => ['id' => self::GROUP_ID, 'type' => 'supergroup', 'title' => '测试群'],
            self::CHANNEL_ID => ['id' => self::CHANNEL_ID, 'type' => 'channel', 'title' => '测试频道', 'username' => 'test_channel'],
            self::NO_POST_CHANNEL_ID => ['id' => self::NO_POST_CHANNEL_ID, 'type' => 'channel', 'title' => '无发帖频道', 'username' => 'no_post_channel'],
            self::OUTSIDER_CHANNEL_ID => ['id' => self::OUTSIDER_CHANNEL_ID, 'type' => 'channel', 'title' => '外部频道'],
            '@test_group' => ['id' => self::GROUP_ID, 'type' => 'supergroup', 'title' => '测试群'],
        ];

        $members = [
            self::GROUP_ID => ['status' => 'administrator'],
            self::CHANNEL_ID => ['status' => 'administrator', 'can_post_messages' => true],
            self::NO_POST_CHANNEL_ID => ['status' => 'administrator', 'can_post_messages' => false],
            self::OUTSIDER_CHANNEL_ID => ['status' => 'member'],
        ];

        $members = array_replace($members, $memberOverrides);

        Http::fake(function (Request $request) use ($chats, $members) {
            $method = basename((string) parse_url($request->url(), PHP_URL_PATH));
            $chatId = $request['chat_id'] ?? null;

            return match ($method) {
                'getChat' => isset($chats[$chatId])
                    ? Http::response(['ok' => true, 'result' => $chats[$chatId]])
                    : Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request'], 400),
                'getChatMember' => isset($members[$chatId])
                    ? Http::response(['ok' => true, 'result' => $members[$chatId]])
                    : Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request'], 400),
                default => Http::response(['ok' => false, 'error_code' => 404], 404),
            };
        });
    }
}
