<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Models\AccessGroup;
use App\Models\MemberAssignment;
use App\Services\MemberCredentialService;
use App\Models\Plan;
use App\Models\TelegramBinding;
use App\Models\TelegramDelivery;
use App\Models\TelegramSetting;
use App\Models\User;
use App\Services\Telegram\TelegramDeliveryService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TelegramMemberMenuTest extends TestCase
{
    use RefreshDatabase;

    private const string SECRET = 'test-webhook-secret';

    private int $update = 8100;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-08 01:15:00', 'UTC'));
        config(['telegram.enabled' => true, 'app.url' => 'https://panel.example.test']);
        TelegramSetting::current()->forceFill([
            'bot_id' => 9000000001, 'bot_username' => 'test_bot',
            'token' => '9000000001:TEST-token', 'is_enabled' => true, 'webhook_secret' => self::SECRET,
        ])->save();
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 123]])]);
    }

    public function test_bound_members_get_menu_buttons_usage_and_an_authenticated_subscription_link(): void
    {
        $binding = $this->binding();
        $plan = Plan::create(['name' => '夜间套餐', 'quota_gib' => 10, 'reset_mode' => ResetMode::Never, 'is_active' => true]);
        MemberAssignment::create([
            'user_id' => $binding->user_id, 'plan_id' => $plan->id, 'assigned_at' => now()->subDay(), 'expires_at' => now()->addDay(),
        ]);

        $this->message($binding, '/start');
        $menu = $this->reply();
        $this->assertSame([[['text' => '查用量'], ['text' => '管理订阅']], [['text' => '通知设置']]], $menu->reply_markup['keyboard']);
        $this->assertSame('sent', app(TelegramDeliveryService::class)->send($menu->id)['outcome']);
        Http::assertSent(fn (Request $request) => $request['reply_markup'] === $menu->reply_markup);

        $this->message($binding, '查用量');
        $text = $this->reply()->text;
        $this->assertStringContainsString('套餐：夜间套餐', $text);
        $this->assertStringContainsString('有效期至：2026-12-09 09:15', $text);
        $this->assertStringContainsString('https://panel.example.test/usage', $text);

        $this->message($binding, '管理订阅');
        $this->assertSame('https://panel.example.test/subscription', $this->reply()->reply_markup['inline_keyboard'][0][0]['url']);
        $this->get(route('subscription.show'))->assertRedirect(route('login'));
    }

    public function test_subscription_pages_show_only_current_authorized_node_and_host_information(): void
    {
        $binding = $this->binding();
        app(MemberCredentialService::class)->create(User::factory()->admin()->create(), $binding->user);
        $plan = Plan::create(['name' => '套餐', 'quota_gib' => null, 'reset_mode' => ResetMode::Never, 'is_active' => true]);
        MemberAssignment::create(['user_id' => $binding->user_id, 'plan_id' => $plan->id, 'assigned_at' => now()]);
        $group = AccessGroup::create(['name' => '授权组', 'is_active' => true]);
        $plan->accessGroups()->attach($group);
        $vps = $this->makeVps(['mobile_route' => 'CMIN2', 'egress_mbps' => 200]);
        $this->makeNode(['name' => '未授权', 'is_active' => true], $vps);
        foreach (range(1, 9) as $i) {
            $node = $this->makeNode(['name' => '节点'.$i, 'is_active' => true, 'sort_order' => $i], $vps);
            $node->accessGroups()->attach($group);
        }

        $send = function (string $command) use ($binding): string {
            $this->travel(2)->seconds();
            $this->message($binding, $command);
            $this->assertSame('sent', app(TelegramDeliveryService::class)->send($this->reply()->id)['outcome']);

            return Http::recorded()->last()[0]['text'];
        };
        $text = $send('管理订阅');
        foreach (['节点1', '节点8', '移动 CMIN2 · 整机出站 200 Mbps', '/subscription 2'] as $expected) {
            $this->assertStringContainsString($expected, $text);
        }
        foreach (['节点9', '未授权', $vps->public_address, $node->api_key, $binding->user->credential->subscription_token] as $hidden) {
            $this->assertStringNotContainsString($hidden, $text);
        }
        $this->assertStringContainsString('节点9', $send('/subscription 2'));
        $this->message($binding, '/subscription');
        $group->update(['is_active' => false]);
        $this->travel(2)->seconds();
        $this->assertSame('sent', app(TelegramDeliveryService::class)->send($this->reply()->id)['outcome']);
        $this->assertSame('当前没有可用的订阅节点。', Http::recorded()->last()[0]['text']);
    }

    public function test_notification_buttons_restore_only_the_selected_category_after_stop(): void
    {
        $binding = $this->binding();
        $this->message($binding, '/stop');
        $this->message($binding, '/notifications');
        $this->assertStringContainsString('到期提醒：已关闭', $this->reply()->text);

        $this->message($binding, '开启到期提醒');
        $this->message($binding, '开启流量预警');
        $binding->refresh();
        $this->assertTrue($binding->expiry_reminders_enabled);
        $this->assertTrue($binding->quota_alerts_enabled);
        $this->assertFalse($binding->daily_enabled);
        $this->assertFalse($binding->announcement_enabled);

        $this->message($binding, '关闭到期提醒');
        $this->assertStringContainsString('到期提醒：已关闭', $this->reply()->text);
        $this->assertTrue($binding->fresh()->quota_alerts_enabled);
        $this->assertFalse($binding->fresh()->expiry_reminders_enabled);
    }

    public function test_preferences_require_the_bound_sender_and_a_private_chat(): void
    {
        $binding = $this->binding();
        $this->message($binding, '开启到期提醒', sender: $binding->telegram_user_id + 1);
        $this->assertStringContainsString('尚未绑定', $this->reply()->text);
        $this->assertNull($this->reply()->reply_markup);
        $this->message($binding, '开启到期提醒', type: 'group');
        $this->assertSame(1, TelegramDelivery::query()->count());
        $this->assertFalse($binding->fresh()->expiry_reminders_enabled);
    }

    public function test_personal_replies_are_rechecked_before_sending(): void
    {
        $binding = $this->binding();
        $this->message($binding, '/usage');
        $reply = $this->reply();
        $this->assertSame($binding->id, $reply->binding_id);
        $binding->user->forceFill(['is_active' => false])->save();

        $this->assertSame('cancelled', app(TelegramDeliveryService::class)->send($reply->id)['outcome']);
        $this->assertSame('member_inactive', $reply->fresh()->error_code);
        Http::assertNothingSent();
    }

    private function binding(): TelegramBinding
    {
        $member = User::factory()->create();

        return TelegramBinding::create(['user_id' => $member->id, 'chat_id' => 700000 + $member->id, 'telegram_user_id' => 900000 + $member->id]);
    }

    private function message(TelegramBinding $binding, string $text, ?int $sender = null, string $type = 'private'): void
    {
        $this->withHeaders(['X-Telegram-Bot-Api-Secret-Token' => self::SECRET])
            ->postJson('https://telegram-hook.example.test/api/telegram/webhook', [
                'update_id' => $this->update++,
                'message' => [
                    'chat' => ['id' => $binding->chat_id, 'type' => $type],
                    'from' => ['id' => $sender ?? $binding->telegram_user_id, 'is_bot' => false],
                    'text' => $text,
                ],
            ])->assertOk();
    }

    private function reply(): TelegramDelivery
    {
        return TelegramDelivery::query()->where('kind', TelegramDelivery::KIND_REPLY)->latest('id')->firstOrFail();
    }
}
