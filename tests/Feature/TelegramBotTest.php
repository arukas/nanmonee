<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramMessage;
use App\Models\TelegramDelivery;
use App\Models\TelegramSetting;
use App\Models\TelegramSettingOperation;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Telegram\TelegramDeliveryService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TelegramBotTest extends TestCase
{
    use RefreshDatabase;

    private const string TOKEN = '123456:TEST-token_abc';

    private const int BOT_ID = 123456789;

    private const int GROUP_ID = -1000000000001;

    private const string SECRET = 'webhook-secret-token';

    public function test_the_environment_switch_is_a_strict_boolean(): void
    {
        $repository = Env::getRepository();
        $original = $repository->get('TELEGRAM_SERVICE_ENABLE');

        try {
            foreach ([
                'true' => true, '1' => true, 'on' => true, 'yes' => true,
                'false' => false, '0' => false, 'off' => false, 'no' => false,
                'maybe' => false, '2' => false, '' => false,
            ] as $raw => $expected) {
                $raw === ''
                    ? $repository->clear('TELEGRAM_SERVICE_ENABLE')
                    : $repository->set('TELEGRAM_SERVICE_ENABLE', (string) $raw);
                $config = require base_path('config/telegram.php');
                $this->assertSame($expected, $config['enabled'], 'Value: '.var_export($raw, true));
            }
        } finally {
            $original === null
                ? $repository->clear('TELEGRAM_SERVICE_ENABLE')
                : $repository->set('TELEGRAM_SERVICE_ENABLE', $original);
        }
    }

    public function test_the_initial_group_id_must_be_a_non_zero_integer(): void
    {
        $repository = Env::getRepository();
        $original = $repository->get('TELEGRAM_GROUP_ID');

        try {
            foreach (['-1000000000001' => self::GROUP_ID, '0' => null, 'abc' => null, '' => null] as $raw => $expected) {
                $raw === ''
                    ? $repository->clear('TELEGRAM_GROUP_ID')
                    : $repository->set('TELEGRAM_GROUP_ID', (string) $raw);
                $config = require base_path('config/telegram.php');
                $this->assertSame($expected, $config['group_id'], 'Value: '.var_export($raw, true));
            }
        } finally {
            $original === null
                ? $repository->clear('TELEGRAM_GROUP_ID')
                : $repository->set('TELEGRAM_GROUP_ID', $original);
        }
    }

    public function test_telegram_settings_are_admin_only_and_respect_account_state(): void
    {
        $this->get(route('settings.telegram.edit'))->assertRedirect(route('login'));
        $this->signIn(User::factory()->create())->get(route('settings.telegram.edit'))->assertForbidden();

        $inactive = User::factory()->admin()->create(['is_active' => false]);
        $this->signIn($inactive)->get(route('settings.telegram.edit'))->assertRedirect(route('login'));

        $admin = User::factory()->admin()->create();
        $this->signIn($admin)->get(route('settings.telegram.edit'))->assertOk()
            ->assertSee('接入状态')->assertSee('从环境导入')->assertSee('更换 Bot Token');
        $this->assertDatabaseCount('telegram_settings', 1);
    }

    public function test_import_verifies_the_bot_and_stores_the_token_encrypted(): void
    {
        $this->fakeTelegram();
        config(['telegram.bot_token' => self::TOKEN, 'telegram.group_id' => self::GROUP_ID]);
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);

        $this->post(route('settings.telegram.import'))->assertRedirect(route('settings.telegram.edit'))
            ->assertSessionHasNoErrors()->assertSessionHas('status');

        $settings = TelegramSetting::current()->fresh();
        $this->assertSame(self::BOT_ID, $settings->bot_id);
        $this->assertSame('test_bot', $settings->bot_username);
        $this->assertSame(self::TOKEN, $settings->token);
        $this->assertSame(self::GROUP_ID, $settings->announcement_chat_id);
        $this->assertSame('测试群', $settings->announcement_chat_title);
        $this->assertSame('supergroup', $settings->announcement_chat_type);
        $this->assertNotNull($settings->verified_at);
        $this->assertFalse($settings->is_enabled);

        $raw = (string) DB::table('telegram_settings')->where('id', 1)->value('token');
        $this->assertNotSame(self::TOKEN, $raw);
        $this->assertStringNotContainsString(self::TOKEN, $raw);

        $operation = TelegramSettingOperation::sole();
        $this->assertSame('imported', $operation->action);
        $this->assertSame($admin->id, $operation->actor_id);
        $this->assertArrayNotHasKey('token', $operation->values_after);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/getMe'));
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/getChat')
            && $request['chat_id'] === self::GROUP_ID);
    }

    public function test_import_failure_changes_nothing(): void
    {
        $this->fakeTelegram(['getMe' => Http::response(['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized'], 401)]);
        config(['telegram.bot_token' => self::TOKEN, 'telegram.group_id' => self::GROUP_ID]);
        $this->signIn(User::factory()->admin()->create());

        $this->post(route('settings.telegram.import'))->assertRedirect(route('settings.telegram.edit'))
            ->assertSessionHasErrors('telegram');

        $settings = TelegramSetting::current()->fresh();
        $this->assertNull($settings->bot_id);
        $this->assertNull($settings->token);
        $this->assertNull($settings->announcement_chat_id);
        $this->assertDatabaseCount('telegram_setting_operations', 0);
    }

    public function test_the_same_bot_can_replace_its_token_without_losing_configuration(): void
    {
        $this->fakeTelegram();
        $settings = $this->verifiedSettings();
        $settings->forceFill(['is_enabled' => true, 'announcement_chat_id' => self::GROUP_ID])->save();
        $version = $settings->version;
        $this->signIn(User::factory()->admin()->create());

        $this->put(route('settings.telegram.token.update'), ['token' => '999:NEW-token'])
            ->assertRedirect(route('settings.telegram.edit'))->assertSessionHasNoErrors();

        $settings = $settings->fresh();
        $this->assertSame(self::BOT_ID, $settings->bot_id);
        $this->assertSame('999:NEW-token', $settings->token);
        $this->assertSame($version, $settings->version);
        $this->assertTrue($settings->is_enabled);
        $this->assertSame(self::GROUP_ID, $settings->announcement_chat_id);
    }

    public function test_switching_to_another_bot_resets_targets_and_pending_deliveries(): void
    {
        $settings = $this->verifiedSettings();
        $settings->forceFill(['is_enabled' => true, 'announcement_chat_id' => self::GROUP_ID, 'webhook_url' => 'https://example.test/hook'])->save();
        $delivery = $this->delivery([], $settings);
        $this->signIn(User::factory()->admin()->create());

        $this->fakeTelegram(['getMe' => Http::response(['ok' => true, 'result' => ['id' => 555, 'is_bot' => true, 'first_name' => 'Other', 'username' => 'other_bot']])]);
        $this->put(route('settings.telegram.token.update'), ['token' => '999:OTHER-token'])
            ->assertRedirect()->assertSessionHasNoErrors()->assertSessionHas('status');

        $settings = $settings->fresh();
        $this->assertSame(555, $settings->bot_id);
        $this->assertFalse($settings->is_enabled);
        $this->assertSame(1 + 1, $settings->version);
        $this->assertNull($settings->webhook_url);
        $this->assertNull($settings->announcement_chat_id);
        $delivery->refresh();
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $delivery->status);
        $this->assertSame('bot_changed', $delivery->error_code);
    }

    public function test_enabling_requires_a_verified_bot_and_disabling_cancels_pending_messages(): void
    {
        $this->signIn(User::factory()->admin()->create());
        $this->patch(route('settings.telegram.status'), ['enabled' => true])
            ->assertRedirect()->assertSessionHasErrors('telegram');
        $this->assertFalse(TelegramSetting::current()->fresh()->is_enabled);

        $settings = $this->verifiedSettings();
        $this->patch(route('settings.telegram.status'), ['enabled' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($settings->fresh()->is_enabled);

        $delivery = $this->delivery([], $settings->fresh());
        $this->patch(route('settings.telegram.status'), ['enabled' => '0'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertFalse($settings->fresh()->is_enabled);
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $delivery->fresh()->status);
        $this->assertSame('site_disabled', $delivery->fresh()->error_code);
    }

    #[DataProvider('webhookBaseUrls')]
    public function test_webhook_registration_uses_the_configured_endpoint_and_keeps_the_secret_encrypted(?string $base): void
    {
        $this->fakeTelegram();
        $this->verifiedSettings();
        $this->signIn(User::factory()->admin()->create());
        config(['telegram.webhook_base_url' => $base]);
        $expected = $base === null ? url('api/telegram/webhook') : 'https://hook.example.test:88/api/telegram/webhook';

        $this->put(route('settings.telegram.webhook.update'))->assertRedirect()->assertSessionHasNoErrors();

        $settings = TelegramSetting::current()->fresh();
        $this->assertSame($expected, $settings->webhook_url);
        $this->assertSame(self::SECRET, $settings->webhook_secret);
        $raw = (string) DB::table('telegram_settings')->where('id', 1)->value('webhook_secret');
        $this->assertStringNotContainsString(self::SECRET, $raw);
        $this->assertStringNotContainsString(self::TOKEN, $settings->webhook_url);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/setWebhook')
            && $request['url'] === $expected
            && $request['secret_token'] === $settings->webhook_secret
            && $request['allowed_updates'] === ['message', 'my_chat_member']);
    }

    public static function webhookBaseUrls(): array
    {
        return ['panel URL' => [null], 'dedicated HTTPS host' => ['https://hook.example.test:88/']];
    }

    #[DataProvider('unauthorizedWebhookAttempts')]
    public function test_invalid_webhook_requests_are_rejected_without_writing_receipts(bool $configureSecret, string $providedSecret, bool $configureBot): void
    {
        $settings = TelegramSetting::current();
        if ($configureSecret) {
            $settings->forceFill(['webhook_secret' => self::SECRET])->save();
        }
        if ($configureBot) {
            $settings->forceFill(['bot_id' => self::BOT_ID])->save();
        }

        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => $providedSecret])
            ->postJson(route('telegram.webhook'), $this->updatePayload(1))
            ->assertForbidden();

        $this->assertDatabaseCount('telegram_updates', 0);
        $this->assertDatabaseCount('telegram_deliveries', 0);
    }

    public static function unauthorizedWebhookAttempts(): array
    {
        return [
            'no configured secret' => [false, self::SECRET, true],
            'missing header' => [true, '', true],
            'wrong header' => [true, 'wrong', true],
            'no bot identity' => [true, self::SECRET, false],
        ];
    }

    public function test_a_disabled_environment_acknowledges_but_does_not_process_updates(): void
    {
        $this->verifiedSettings();
        config(['telegram.enabled' => false]);

        $this->postUpdate($this->updatePayload(10))->assertOk();

        $this->assertSame(1, TelegramUpdate::count());
        $this->assertSame(0, TelegramDelivery::count());
        $this->assertSame(0, TelegramSettingOperation::count());
    }

    public function test_a_disabled_site_records_the_update_without_reply(): void
    {
        $this->verifiedSettings();
        $this->postUpdate($this->updatePayload(11))->assertOk();
        $this->assertSame(1, TelegramUpdate::count());
        $this->assertSame(0, TelegramDelivery::count());
    }

    public function test_help_replies_once_for_duplicate_updates_and_sends_plain_text(): void
    {
        $this->fakeTelegram();
        $settings = $this->verifiedSettings();
        $settings->forceFill(['is_enabled' => true])->save();

        $this->postUpdate($this->updatePayload(20, '/help'))->assertOk();
        $this->postUpdate($this->updatePayload(20, '/help'))->assertOk();

        $this->assertSame(1, TelegramUpdate::count());
        $delivery = TelegramDelivery::sole();
        $this->assertSame(TelegramDelivery::KIND_REPLY, $delivery->kind);
        $this->assertSame(777, $delivery->chat_id);
        $this->assertSame(TelegramDelivery::STATUS_SENT, $delivery->status);
        $this->assertSame(9001, $delivery->telegram_message_id);
        $this->assertStringContainsString('/help', $delivery->text);
        $this->assertStringContainsString(url('/'), $delivery->text);
        $this->assertStringNotContainsString('secret', strtolower($delivery->text));

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === 777
            && $request['disable_web_page_preview'] === true
            && ! isset($request['parse_mode']));
    }

    public function test_group_messages_and_non_command_messages_are_ignored(): void
    {
        $this->fakeTelegram();
        $settings = $this->verifiedSettings();
        $settings->forceFill(['is_enabled' => true])->save();

        $group = $this->updatePayload(30, '/help');
        $group['message']['chat']['type'] = 'supergroup';
        $this->postUpdate($group)->assertOk();

        $text = $this->updatePayload(31, 'hello');
        $this->postUpdate($text)->assertOk();

        $bot = $this->updatePayload(32, '/help');
        $bot['message']['from']['is_bot'] = true;
        $this->postUpdate($bot)->assertOk();

        $this->assertSame(0, TelegramDelivery::count());
        $this->assertSame(3, TelegramUpdate::count());
    }

    public function test_unknown_commands_get_a_help_hint(): void
    {
        $this->fakeTelegram();
        $settings = $this->verifiedSettings();
        $settings->forceFill(['is_enabled' => true])->save();

        $this->postUpdate($this->updatePayload(33, '/unknown@test_bot'))->assertOk();

        $delivery = TelegramDelivery::sole();
        $this->assertStringStartsWith('未知命令。', $delivery->text);
    }

    public function test_delivery_is_cancelled_when_the_environment_or_site_switch_is_off(): void
    {
        $settings = $this->verifiedSettings();
        $delivery = $this->delivery([], $settings);
        config(['telegram.enabled' => false]);

        $this->assertSame('cancelled', app(TelegramDeliveryService::class)->send($delivery->id)['outcome']);
        $this->assertSame('service_disabled', $delivery->fresh()->error_code);

        config(['telegram.enabled' => true]);
        $delivery = $this->delivery(['dedupe_key' => 'reply:2:2'], $settings);
        $settings->forceFill(['is_enabled' => false])->save();

        $this->assertSame('cancelled', app(TelegramDeliveryService::class)->send($delivery->id)['outcome']);
        $this->assertSame('site_disabled', $delivery->fresh()->error_code);
    }

    public function test_delivery_is_cancelled_when_the_configuration_changed(): void
    {
        $settings = $this->verifiedSettings();
        $delivery = $this->delivery(['setting_version' => $settings->version + 1], $settings);

        $this->assertSame('cancelled', app(TelegramDeliveryService::class)->send($delivery->id)['outcome']);
        $this->assertSame('configuration_changed', $delivery->fresh()->error_code);
    }

    public function test_rate_limited_delivery_stays_pending_and_waits_for_retry_after(): void
    {
        $this->fakeTelegram(['sendMessage' => Http::response([
            'ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests',
            'parameters' => ['retry_after' => 42],
        ], 429)]);
        $settings = $this->verifiedSettings();
        $settings->forceFill(['is_enabled' => true])->save();
        $delivery = $this->delivery([], $settings);

        $result = app(TelegramDeliveryService::class)->send($delivery->id);

        $this->assertSame('retry', $result['outcome']);
        $this->assertSame(42, $result['delay']);
        $delivery->refresh();
        $this->assertSame(TelegramDelivery::STATUS_PENDING, $delivery->status);
        $this->assertSame(1, $delivery->attempts);
    }

    public function test_a_transport_failure_is_recorded_as_unknown_and_not_retried(): void
    {
        Http::fake(fn () => throw new ConnectionException('timed out'));
        $settings = $this->verifiedSettings();
        $settings->forceFill(['is_enabled' => true])->save();
        $delivery = $this->delivery([], $settings);

        $result = app(TelegramDeliveryService::class)->send($delivery->id);

        $this->assertSame('unknown', $result['outcome']);
        $delivery->refresh();
        $this->assertSame(TelegramDelivery::STATUS_UNKNOWN, $delivery->status);
        $this->assertSame('unknown_result', $delivery->error_code);
    }

    public function test_permanent_rejections_fail_without_retrying(): void
    {
        $this->fakeTelegram(['sendMessage' => Http::response([
            'ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user',
        ], 403)]);
        $settings = $this->verifiedSettings();
        $settings->forceFill(['is_enabled' => true])->save();
        $delivery = $this->delivery([], $settings);

        $this->assertSame('failed', app(TelegramDeliveryService::class)->send($delivery->id)['outcome']);
        $this->assertSame(TelegramDelivery::STATUS_FAILED, $delivery->fresh()->status);
        $this->assertSame('blocked', $delivery->fresh()->error_code);
    }

    public function test_an_invalid_token_stops_sending_and_cancels_other_pending_messages(): void
    {
        $this->fakeTelegram(['sendMessage' => Http::response([
            'ok' => false, 'error_code' => 401, 'description' => 'Unauthorized',
        ], 401)]);
        $settings = $this->verifiedSettings();
        $settings->forceFill(['is_enabled' => true])->save();
        $first = $this->delivery([], $settings);
        $second = $this->delivery(['dedupe_key' => 'reply:3:3'], $settings);
        $version = $settings->version;

        $this->assertSame('failed', app(TelegramDeliveryService::class)->send($first->id)['outcome']);

        $settings = $settings->fresh();
        $this->assertFalse($settings->is_enabled);
        $this->assertSame('token_invalid', $settings->last_error_code);
        $this->assertSame($version + 1, $settings->version);
        $this->assertSame('token_invalid', $first->fresh()->error_code);
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $second->fresh()->status);
        $this->assertSame('token_invalid', $second->fresh()->error_code);
    }

    public function test_server_errors_retry_with_backoff_until_the_attempt_limit(): void
    {
        $this->fakeTelegram(['sendMessage' => Http::response(['ok' => false, 'error_code' => 502, 'description' => 'Bad Gateway'], 502)]);
        $settings = $this->verifiedSettings();
        $settings->forceFill(['is_enabled' => true])->save();
        $delivery = $this->delivery([], $settings);

        $first = app(TelegramDeliveryService::class)->send($delivery->id);
        $this->assertSame('retry', $first['outcome']);
        $this->assertSame(5, $first['delay']);

        $delivery->forceFill(['attempts' => (int) config('telegram.max_attempts')])->save();
        Cache::flush();
        $this->assertSame('failed', app(TelegramDeliveryService::class)->send($delivery->id)['outcome']);
        $this->assertSame('telegram_unavailable', $delivery->fresh()->error_code);
    }

    public function test_the_scanner_requeues_lost_pending_records_and_marks_interrupted_sends_unknown(): void
    {
        Queue::fake();
        $settings = $this->verifiedSettings();
        $pending = $this->delivery([], $settings);
        $sending = $this->delivery(['dedupe_key' => 'reply:4:4'], $settings);
        TelegramDelivery::whereKey($pending->id)->update(['updated_at' => now()->subMinutes(2)]);
        TelegramDelivery::whereKey($sending->id)->update(['status' => TelegramDelivery::STATUS_SENDING, 'updated_at' => now()->subMinutes(5)]);

        $this->artisan('telegram:scan')->assertSuccessful();

        Queue::assertPushed(SendTelegramMessage::class, 1);
        $this->assertSame(TelegramDelivery::STATUS_PENDING, $pending->fresh()->status);
        $this->assertSame(TelegramDelivery::STATUS_UNKNOWN, $sending->fresh()->status);
        $this->assertSame('worker_interrupted', $sending->fresh()->error_code);
    }

    public function test_the_scanner_does_not_duplicate_a_delivery_with_a_fresh_queue_lease(): void
    {
        Queue::fake();
        $settings = $this->verifiedSettings();
        $pending = $this->delivery([], $settings);
        TelegramDelivery::whereKey($pending->id)->update(['updated_at' => now()->subMinutes(2)]);

        $this->artisan('telegram:scan')->assertSuccessful();
        $this->artisan('telegram:scan')->assertSuccessful();

        Queue::assertPushed(SendTelegramMessage::class, 1);
    }

    public function test_the_scanner_requeues_a_delivery_after_its_queue_lease_expires(): void
    {
        Queue::fake();
        $settings = $this->verifiedSettings();
        $pending = $this->delivery([], $settings);
        TelegramDelivery::whereKey($pending->id)->update([
            'queued_at' => now()->subMinutes(11),
            'updated_at' => now()->subMinutes(2),
        ]);

        $this->artisan('telegram:scan')->assertSuccessful();

        Queue::assertPushed(SendTelegramMessage::class, 1);
    }

    public function test_diagnostics_never_expose_secrets_and_do_not_reregister_the_webhook(): void
    {
        $this->fakeTelegram();
        $settings = $this->verifiedSettings();
        $settings->forceFill(['webhook_url' => url('api/telegram/webhook'), 'webhook_secret' => self::SECRET])->save();
        $this->signIn(User::factory()->admin()->create());

        $this->post(route('settings.telegram.diagnostics'))->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('telegram_diagnostics', fn (array $data) => $data['bot_ok'] === true && $data['pending_updates'] === 0);

        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/setWebhook'));

        $this->get(route('settings.telegram.edit'))->assertOk()
            ->assertDontSee(self::TOKEN)->assertDontSee(self::SECRET)
            ->assertDontSee('TEST-token_abc');
    }

    public function test_telegram_setting_changes_appear_in_the_operation_history(): void
    {
        $this->fakeTelegram();
        $this->verifiedSettings();
        $this->signIn(User::factory()->admin()->create());

        $this->put(route('settings.telegram.webhook.update'))->assertRedirect();
        $this->get(route('operations.index'))->assertOk()
            ->assertSee('Telegram 设置')->assertSee('注册 Webhook');
    }

    public function test_recent_deliveries_use_column_header_scopes(): void
    {
        $this->delivery();
        $this->signIn(User::factory()->admin()->create());

        $this->get(route('settings.telegram.edit'))->assertOk()
            ->assertSee('<thead><tr><th scope="col">类型</th><th scope="col">目标</th><th scope="col">状态</th><th scope="col">尝试</th><th scope="col">时间</th><th scope="col">错误码</th></tr></thead>', false);
    }

    private function verifiedSettings(): TelegramSetting
    {
        $settings = TelegramSetting::current();
        $settings->forceFill([
            'bot_id' => self::BOT_ID,
            'bot_username' => 'test_bot',
            'bot_name' => 'Test Bot',
            'token' => self::TOKEN,
            'verified_at' => now(),
            'webhook_secret' => self::SECRET,
            'is_enabled' => false,
            'version' => 1,
        ])->save();

        return $settings;
    }

    private function delivery(array $attributes = [], ?TelegramSetting $settings = null): TelegramDelivery
    {
        $settings ??= TelegramSetting::current();

        return TelegramDelivery::query()->create([
            'bot_id' => $settings->bot_id,
            'kind' => TelegramDelivery::KIND_REPLY,
            'dedupe_key' => $attributes['dedupe_key'] ?? 'reply:1:1',
            'chat_id' => 777,
            'setting_version' => $settings->version,
            'text' => '测试消息',
            'status' => TelegramDelivery::STATUS_PENDING,
            ...$attributes,
        ]);
    }

    private function updatePayload(int $updateId, string $text = '/help'): array
    {
        return [
            'update_id' => $updateId,
            'message' => [
                'message_id' => $updateId,
                'from' => ['id' => 777, 'is_bot' => false, 'first_name' => 'Tester'],
                'chat' => ['id' => 777, 'type' => 'private', 'first_name' => 'Tester'],
                'date' => time(),
                'text' => $text,
            ],
        ];
    }

    private function postUpdate(array $payload): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])
            ->postJson(route('telegram.webhook'), $payload);
    }

    private function fakeTelegram(array $overrides = []): void
    {
        Http::fake(function (Request $request) use ($overrides) {
            $path = parse_url($request->url(), PHP_URL_PATH) ?: '';
            $method = basename($path);

            if (isset($overrides[$method])) {
                return $overrides[$method];
            }

            return match ($method) {
                'getMe' => Http::response(['ok' => true, 'result' => [
                    'id' => self::BOT_ID, 'is_bot' => true, 'first_name' => 'Test Bot', 'username' => 'test_bot',
                ]]),
                'getChat' => Http::response(['ok' => true, 'result' => [
                    'id' => self::GROUP_ID, 'type' => 'supergroup', 'title' => '测试群',
                ]]),
                'getChatMember' => Http::response(['ok' => true, 'result' => ['status' => 'administrator']]),
                'setWebhook' => Http::response(['ok' => true, 'result' => true]),
                'deleteWebhook' => Http::response(['ok' => true, 'result' => true]),
                'getWebhookInfo' => Http::response(['ok' => true, 'result' => [
                    'url' => url('api/telegram/webhook'), 'pending_update_count' => 0,
                ]]),
                'sendMessage' => Http::response(['ok' => true, 'result' => ['message_id' => 9001]]),
                default => Http::response(['ok' => false, 'error_code' => 404, 'description' => 'Not Found'], 404),
            };
        });
    }
}
