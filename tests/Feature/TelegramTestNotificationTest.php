<?php

namespace Tests\Feature;

use App\Jobs\SendTelegramMessage;
use App\Models\TelegramBinding;
use App\Models\TelegramDelivery;
use App\Models\TelegramSetting;
use App\Models\User;
use App\Services\Telegram\TelegramDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TelegramTestNotificationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        config(['telegram.enabled' => true]);
        TelegramSetting::current()->forceFill([
            'bot_id' => 9000000001, 'bot_username' => 'test_bot',
            'token' => '9000000001:TEST-token', 'is_enabled' => true,
        ])->save();
        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_test_notification_targets_only_the_current_binding_and_reports_the_result(): void
    {
        $binding = $this->binding();
        $other = $this->binding();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);

        $this->signIn($binding->user)->get(route('telegram.show'))->assertOk()->assertSee('发送测试通知');
        $this->post(route('telegram.test'), ['chat_id' => $other->chat_id, 'binding_id' => $other->id])
            ->assertRedirect(route('telegram.show'))->assertSessionHasNoErrors();
        $this->post(route('telegram.test'))->assertRedirect(route('telegram.show'));
        $delivery = TelegramDelivery::query()->where('kind', TelegramDelivery::KIND_TEST)->sole();
        $this->assertSame($binding->id, $delivery->binding_id);
        $this->assertSame($binding->chat_id, $delivery->chat_id);
        Queue::assertPushed(SendTelegramMessage::class, 1);
        $this->get(route('telegram.show'))->assertOk()->assertSee('最近的测试通知')->assertSee('发送中');

        $this->assertSame('sent', app(TelegramDeliveryService::class)->send($delivery->id)['outcome']);
        Http::assertSent(fn (Request $request) => $request['chat_id'] === $binding->chat_id);
        $this->get(route('telegram.show'))->assertOk()->assertSee('已发送');
        $this->assertFalse($binding->fresh()->daily_enabled);

        $this->signIn($other->user)->get(route('telegram.show'))->assertOk()->assertDontSee('最近的测试通知');
    }

    public function test_unbound_and_disabled_accounts_cannot_use_test_messages(): void
    {
        $this->post(route('telegram.test'))->assertRedirect(route('login'));
        $this->signIn(User::factory()->create())
            ->post(route('telegram.test'))->assertRedirect(route('telegram.show'))->assertSessionHasErrors('telegram');

        $binding = $this->binding();
        config(['telegram.enabled' => false]);
        $this->signIn($binding->user)
            ->post(route('telegram.test'))->assertRedirect(route('telegram.show'))->assertSessionHasErrors('telegram');

        Queue::assertNothingPushed();
        $this->assertDatabaseCount('telegram_deliveries', 0);
    }

    public function test_blocked_test_delivery_reports_a_safe_explanation_to_the_member(): void
    {
        $binding = $this->binding();
        Http::fake(['https://api.telegram.org/*' => Http::response([
            'ok' => false, 'error_code' => 403, 'description' => 'provider-only failure detail',
        ], 403)]);

        $this->signIn($binding->user)->post(route('telegram.test'))->assertRedirect();
        $delivery = TelegramDelivery::query()->sole();

        $this->assertSame('failed', app(TelegramDeliveryService::class)->send($delivery->id)['outcome']);
        $this->get(route('telegram.show'))->assertOk()
            ->assertSee('发送失败，请确认 Bot 可以私聊你')
            ->assertDontSee('provider-only failure detail');
    }

    private function binding(): TelegramBinding
    {
        $member = User::factory()->create();

        return TelegramBinding::create([
            'user_id' => $member->id, 'chat_id' => 700000 + $member->id, 'telegram_user_id' => 900000 + $member->id,
            'daily_enabled' => false, 'announcement_enabled' => false,
        ]);
    }
}
