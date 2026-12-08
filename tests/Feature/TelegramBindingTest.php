<?php

namespace Tests\Feature;

use App\Models\TelegramBinding;
use App\Models\TelegramBindingTicket;
use App\Models\TelegramDelivery;
use App\Models\TelegramSetting;
use App\Models\User;
use App\Services\Telegram\TelegramDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TelegramBindingTest extends TestCase
{
    use RefreshDatabase;

    private const int BOT_ID = 9000000001;

    private const string SECRET = 'webhook-secret-token';

    private int $updateId = 100;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
    }

    public function test_a_member_generates_a_ten_minute_ticket_that_is_stored_only_as_a_hash(): void
    {
        $this->enableBot();
        $user = User::factory()->create();
        $this->signIn($user);

        $this->post(route('telegram.ticket'))->assertRedirect()->assertSessionHasNoErrors();

        $state = $this->app['session.store']->get('telegram_ticket');
        $this->assertIsArray($state);
        $token = $state['token'];

        $ticket = TelegramBindingTicket::query()->sole();
        $this->assertSame($user->id, $ticket->user_id);
        $this->assertSame(hash('sha256', $token), $ticket->token_hash);
        $this->assertSame(10, (int) round(now()->diffInMinutes($ticket->expires_at)));
        $this->assertNull($ticket->used_at);
        $this->assertStringNotContainsString($token, json_encode((array) DB::table('telegram_binding_tickets')->first()));

        $this->get(route('telegram.show'))->assertOk()
            ->assertSee('/start '.$token)
            ->assertSee('https://t.me/test_bot?start='.$token);
    }

    public function test_start_records_the_chat_and_the_member_confirms_the_binding_on_the_web(): void
    {
        $this->enableBot();
        $user = User::factory()->create();
        $this->signIn($user);

        $token = $this->createTicketToken();
        $this->postUpdate('/start '.$token, 9001)->assertOk();

        $ticket = TelegramBindingTicket::query()->sole();
        $this->assertNotNull($ticket->scanned_at);
        $this->assertSame(9001, $ticket->chat_id);
        $this->assertSame(9001, $ticket->telegram_user_id);
        $this->assertDatabaseCount('telegram_bindings', 0);

        $reply = TelegramDelivery::query()->where('kind', TelegramDelivery::KIND_REPLY)->sole();
        $this->assertStringContainsString('/telegram', $reply->text);
        $this->assertStringContainsString('确认绑定', $reply->text);

        $this->post(route('telegram.confirm', $ticket))->assertRedirect()->assertSessionHasNoErrors();

        $binding = TelegramBinding::query()->sole();
        $this->assertSame($user->id, $binding->user_id);
        $this->assertSame(9001, $binding->chat_id);
        $this->assertSame(9001, $binding->telegram_user_id);
        $this->assertTrue($binding->daily_enabled);
        $this->assertTrue($binding->announcement_enabled);
        $this->assertSame(1, $binding->version);
        $this->assertNotNull($ticket->fresh()->used_at);
        $this->assertSame(0, TelegramBindingTicket::query()->whereNull('used_at')->count());
    }

    public function test_a_ticket_cannot_be_confirmed_before_start_or_after_it_expires(): void
    {
        $this->enableBot();
        $this->signIn(User::factory()->create());

        $token = $this->createTicketToken();
        $ticket = TelegramBindingTicket::query()->sole();

        $this->post(route('telegram.confirm', $ticket))->assertRedirect()->assertSessionHasErrors('telegram');
        $this->assertDatabaseCount('telegram_bindings', 0);

        $this->postUpdate('/start '.$token, 9001)->assertOk();
        $ticket->forceFill(['expires_at' => now()->subMinute()])->save();

        $this->post(route('telegram.confirm', $ticket))->assertRedirect()->assertSessionHasErrors('telegram');
        $this->assertDatabaseCount('telegram_bindings', 0);
    }

    public function test_used_tickets_and_tickets_of_other_members_cannot_be_replayed(): void
    {
        $this->enableBot();
        $owner = User::factory()->create();
        $stranger = User::factory()->create();

        $this->signIn($owner);
        $token = $this->createTicketToken();
        $this->postUpdate('/start '.$token, 9001)->assertOk();
        $ticket = TelegramBindingTicket::query()->sole();
        $this->post(route('telegram.confirm', $ticket))->assertRedirect();
        $this->assertDatabaseCount('telegram_bindings', 1);

        $this->postUpdate('/start '.$token, 9001)->assertOk();
        $replay = TelegramDelivery::query()->where('kind', TelegramDelivery::KIND_REPLY)->latest('id')->first();
        $this->assertStringContainsString('票据无效或已被使用', $replay->text);

        $this->signIn($stranger);
        $this->post(route('telegram.confirm', $ticket))->assertNotFound();

        $this->signIn($owner);
        $token = $this->createTicketToken();
        $this->postUpdate('/start '.$token, 9002)->assertOk();
        $ticket = TelegramBindingTicket::query()->where('used_at', null)->sole();

        $this->signIn($stranger);
        $this->post(route('telegram.confirm', $ticket))->assertNotFound();
        $this->assertDatabaseCount('telegram_bindings', 1);
    }

    public function test_a_chat_already_bound_to_another_member_is_rejected(): void
    {
        $this->enableBot();
        $owner = User::factory()->create();
        $other = User::factory()->create();
        TelegramBinding::query()->create([
            'user_id' => $owner->id,
            'telegram_user_id' => 9001,
            'chat_id' => 9001,
            'version' => 1,
        ]);

        $this->signIn($other);
        $token = $this->createTicketToken();
        $this->postUpdate('/start '.$token, 9001)->assertOk();

        $ticket = TelegramBindingTicket::query()->sole();
        $this->assertNull($ticket->scanned_at);
        $reply = TelegramDelivery::query()->where('kind', TelegramDelivery::KIND_REPLY)->sole();
        $this->assertStringContainsString('已绑定其他账号', $reply->text);

        $this->post(route('telegram.confirm', $ticket))->assertRedirect()->assertSessionHasErrors('telegram');
        $this->assertDatabaseCount('telegram_bindings', 1);
    }

    public function test_rebinding_preserves_preferences_and_cancels_old_chat_deliveries(): void
    {
        $this->enableBot();
        $user = User::factory()->create();
        $binding = TelegramBinding::query()->create([
            'user_id' => $user->id,
            'telegram_user_id' => 9001,
            'chat_id' => 9001,
            'version' => 1,
            'daily_enabled' => false,
            'announcement_enabled' => false,
            'quota_alerts_enabled' => true,
            'expiry_reminders_enabled' => true,
        ]);
        $pending = $this->pendingDelivery($binding, TelegramDelivery::KIND_EXPIRY_REMINDER);
        $test = $this->pendingDelivery($binding, TelegramDelivery::KIND_TEST);

        $this->signIn($user);
        $token = $this->createTicketToken();
        $this->postUpdate('/start '.$token, 9002)->assertOk();
        $ticket = TelegramBindingTicket::query()->sole();
        $this->post(route('telegram.confirm', $ticket))->assertRedirect()->assertSessionHasNoErrors();

        $new = TelegramBinding::query()->sole();
        $this->assertSame(9002, $new->chat_id);
        $this->assertSame(2, $new->version);
        $this->assertNotSame($binding->id, $new->id);
        $this->assertFalse($new->daily_enabled);
        $this->assertFalse($new->announcement_enabled);
        $this->assertTrue($new->quota_alerts_enabled);
        $this->assertTrue($new->expiry_reminders_enabled);
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $test->fresh()->status);
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $pending->fresh()->status);
        $this->assertSame('unbound', $pending->fresh()->error_code);
    }

    public function test_unbinding_removes_the_binding_and_cancels_pending_private_pushes(): void
    {
        $this->enableBot();
        $user = User::factory()->create();
        $binding = $this->bindingFor($user);
        $daily = $this->pendingDelivery($binding, TelegramDelivery::KIND_DAILY);
        $announcement = $this->pendingDelivery($binding, TelegramDelivery::KIND_ANNOUNCEMENT, 'announcement:1');

        $this->signIn($user);
        $this->delete(route('telegram.unbind'))->assertRedirect()->assertSessionHas('status');

        $this->assertDatabaseCount('telegram_bindings', 0);
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $daily->fresh()->status);
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $announcement->fresh()->status);
    }

    public function test_stop_disables_all_categories_and_cancels_queued_pushes(): void
    {
        $this->enableBot();
        $user = User::factory()->create();
        $binding = $this->bindingFor($user);
        $binding->forceFill(['quota_alerts_enabled' => true])->save();
        $daily = $this->pendingDelivery($binding, TelegramDelivery::KIND_DAILY);
        $quota = $this->pendingDelivery($binding, TelegramDelivery::KIND_QUOTA_ALERT, 'quota:stop');

        $this->postUpdate('/stop', 9001)->assertOk();

        $binding->refresh();
        $this->assertFalse($binding->daily_enabled);
        $this->assertFalse($binding->announcement_enabled);
        $this->assertFalse($binding->quota_alerts_enabled);
        $this->assertSame(2, $binding->version);
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $daily->fresh()->status);
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $quota->fresh()->status);

        $reply = TelegramDelivery::query()->where('kind', TelegramDelivery::KIND_REPLY)->sole();
        $this->assertStringContainsString('已停止全部私人推送', $reply->text);

        $binding->forceFill(['quota_alerts_enabled' => true])->save();
        $this->postUpdate('/stop', 9001)->assertOk();
        $this->assertFalse($binding->fresh()->quota_alerts_enabled);
    }

    public function test_preferences_only_cancel_the_disabled_category_and_do_not_bump_the_version_twice(): void
    {
        $this->enableBot();
        $user = User::factory()->create();
        $binding = $this->bindingFor($user);
        $daily = $this->pendingDelivery($binding, TelegramDelivery::KIND_DAILY);
        $announcement = $this->pendingDelivery($binding, TelegramDelivery::KIND_ANNOUNCEMENT, 'announcement:1');

        $this->signIn($user);
        $this->patch(route('telegram.preferences'), ['daily' => '0', 'announcement' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $binding->refresh();
        $this->assertFalse($binding->daily_enabled);
        $this->assertTrue($binding->announcement_enabled);
        $this->assertSame(2, $binding->version);
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $daily->fresh()->status);
        $this->assertSame('unsubscribed', $daily->fresh()->error_code);
        $this->assertSame(TelegramDelivery::STATUS_PENDING, $announcement->fresh()->status);

        $this->patch(route('telegram.preferences'), ['daily' => '0', 'announcement' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(2, $binding->fresh()->version);
    }

    public function test_quota_alert_preference_is_opt_in_and_does_not_cancel_other_categories(): void
    {
        $this->enableBot();
        $user = User::factory()->create();
        $binding = $this->bindingFor($user);
        $daily = $this->pendingDelivery($binding, TelegramDelivery::KIND_DAILY);
        $this->assertFalse($binding->fresh()->quota_alerts_enabled);

        $this->signIn($user)->get(route('telegram.show'))->assertOk()->assertSee('流量预警');
        $this->patch(route('telegram.preferences'), ['daily' => '1', 'announcement' => '1', 'quota_alerts' => 'bad'])
            ->assertSessionHasErrors('quota_alerts');
        $this->patch(route('telegram.preferences'), ['daily' => '1', 'announcement' => '1', 'quota_alerts' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $binding->refresh();
        $this->assertTrue($binding->quota_alerts_enabled);
        $quota = $this->pendingDelivery($binding, TelegramDelivery::KIND_QUOTA_ALERT, 'quota:preferences');
        $this->patch(route('telegram.preferences'), ['daily' => '1', 'announcement' => '1', 'quota_alerts' => '0'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $binding->refresh();
        $this->assertFalse($binding->quota_alerts_enabled);
        $this->assertSame(1, $binding->version);
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $quota->fresh()->status);
        $this->assertSame('unsubscribed', $quota->fresh()->error_code);
        $this->assertSame(TelegramDelivery::STATUS_PENDING, $daily->fresh()->status);
    }

    public function test_deliveries_are_cancelled_before_sending_when_the_binding_version_changed(): void
    {
        $settings = $this->enableBot();
        $user = User::factory()->create();
        $binding = $this->bindingFor($user);
        $delivery = $this->pendingDelivery($binding, TelegramDelivery::KIND_DAILY);
        $binding->forceFill(['version' => 2])->save();

        Http::fake();
        $result = app(TelegramDeliveryService::class)->send($delivery->id);

        $this->assertSame('cancelled', $result['outcome']);
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $delivery->fresh()->status);
        $this->assertSame('binding_changed', $delivery->fresh()->error_code);
        Http::assertNotSent(fn (Request $request) => true);
        $this->assertSame($settings->bot_id, $delivery->fresh()->bot_id);
    }

    public function test_commands_explain_how_to_bind_and_stop_works_without_a_binding(): void
    {
        $this->enableBot();

        $this->postUpdate('/start', 9101)->assertOk();
        $start = TelegramDelivery::query()->where('kind', TelegramDelivery::KIND_REPLY)->sole();
        $this->assertStringContainsString('/telegram', $start->text);
        $this->assertStringContainsString('/start <票据>', $start->text);

        $this->postUpdate('/stop', 9101)->assertOk();
        $stop = TelegramDelivery::query()->where('kind', TelegramDelivery::KIND_REPLY)->latest('id')->first();
        $this->assertStringContainsString('未绑定账号', $stop->text);
    }

    public function test_the_binding_page_requires_login_and_ticket_creation_needs_an_enabled_bot(): void
    {
        $this->get(route('telegram.show'))->assertRedirect(route('login'));

        $this->signIn(User::factory()->create());
        $this->get(route('telegram.show'))->assertOk()->assertSee('站点尚未完成 Bot 接入');
        $this->post(route('telegram.ticket'))->assertRedirect()->assertSessionHasErrors('telegram');
        $this->assertDatabaseCount('telegram_binding_tickets', 0);
    }

    public function test_the_scanner_prunes_old_tickets(): void
    {
        $this->enableBot();
        $user = User::factory()->create();

        $old = TelegramBindingTicket::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', 'old'),
            'expires_at' => now()->subDays(2),
        ]);
        $fresh = TelegramBindingTicket::query()->create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', 'fresh'),
            'expires_at' => now()->addMinutes(5),
        ]);

        $this->artisan('telegram:scan')->assertSuccessful();

        $this->assertDatabaseMissing('telegram_binding_tickets', ['id' => $old->id]);
        $this->assertDatabaseHas('telegram_binding_tickets', ['id' => $fresh->id]);
    }

    private function enableBot(): TelegramSetting
    {
        config(['telegram.enabled' => true]);

        $settings = TelegramSetting::current();
        $settings->forceFill([
            'bot_id' => self::BOT_ID,
            'bot_username' => 'test_bot',
            'bot_name' => 'Test Bot',
            'token' => '123456:TEST-token_abc',
            'verified_at' => now(),
            'webhook_secret' => self::SECRET,
            'webhook_url' => url('api/telegram/webhook'),
            'is_enabled' => true,
            'version' => 1,
        ])->save();

        return $settings;
    }

    private function bindingFor(User $user): TelegramBinding
    {
        return TelegramBinding::query()->create([
            'user_id' => $user->id,
            'telegram_user_id' => 9001,
            'chat_id' => 9001,
            'version' => 1,
        ]);
    }

    private function pendingDelivery(TelegramBinding $binding, string $kind, ?string $dedupe = null): TelegramDelivery
    {
        $settings = TelegramSetting::current();

        return TelegramDelivery::query()->create([
            'bot_id' => $settings->bot_id,
            'kind' => $kind,
            'dedupe_key' => $dedupe ?? $kind.':'.$binding->id,
            'chat_id' => $binding->chat_id,
            'binding_id' => $binding->id,
            'binding_version' => $binding->version,
            'setting_version' => $settings->version,
            'text' => '测试推送',
            'status' => TelegramDelivery::STATUS_PENDING,
        ]);
    }

    private function createTicketToken(): string
    {
        $this->post(route('telegram.ticket'))->assertRedirect()->assertSessionHasNoErrors();

        return (string) $this->app['session.store']->get('telegram_ticket.token');
    }

    private function postUpdate(string $text, int $chatId = 9001): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])
            ->postJson(route('telegram.webhook'), [
                'update_id' => $this->updateId++,
                'message' => [
                    'message_id' => $this->updateId,
                    'from' => ['id' => $chatId, 'is_bot' => false, 'first_name' => 'Tester'],
                    'chat' => ['id' => $chatId, 'type' => 'private', 'first_name' => 'Tester'],
                    'date' => time(),
                    'text' => $text,
                ],
            ]);
    }
}
