<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Jobs\SendTelegramMessage;
use App\Models\MemberAssignment;
use App\Models\Plan;
use App\Models\TelegramBinding;
use App\Models\TelegramDelivery;
use App\Models\TelegramSetting;
use App\Models\User;
use App\Services\Telegram\TelegramDeliveryService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TelegramExpiryReminderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-08 01:15:00', 'UTC'));
        config(['telegram.enabled' => true]);
        TelegramSetting::current()->forceFill([
            'bot_id' => 9000000001, 'bot_username' => 'test_bot',
            'token' => '9000000001:TEST-token', 'is_enabled' => true,
        ])->save();

        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 7]])]);
    }

    public function test_an_opted_in_member_gets_one_reminder_in_the_last_three_days(): void
    {
        $assignment = $this->assignment(['expires_at' => now()->addDays(3)->addSecond()]);

        $this->artisan('telegram:expiry-reminders')->expectsOutput('Telegram expiry reminders: 0 created.')->assertSuccessful();
        $this->travel(1)->seconds();
        $this->artisan('telegram:expiry-reminders')->expectsOutput('Telegram expiry reminders: 1 created.')->assertSuccessful();
        $this->artisan('telegram:expiry-reminders')->expectsOutput('Telegram expiry reminders: 0 created.')->assertSuccessful();

        $delivery = TelegramDelivery::query()->where('kind', TelegramDelivery::KIND_EXPIRY_REMINDER)->sole();
        $this->assertSame($assignment->member->telegramBinding->chat_id, $delivery->chat_id);
        $this->assertStringContainsString('2026-12-11 09:15（Asia/Singapore）', $delivery->text);
        $this->assertStringContainsString(url('/usage'), $delivery->text);
        $this->assertSame('sent', app(TelegramDeliveryService::class)->send($delivery->id)['outcome']);
        $this->assertSame('skip', app(TelegramDeliveryService::class)->send($delivery->id)['outcome']);
        Queue::assertPushed(SendTelegramMessage::class, 1);
        Http::assertSentCount(1);
    }

    public function test_a_changed_deadline_cancels_the_old_reminder_and_can_get_its_own(): void
    {
        $assignment = $this->assignment();
        $this->artisan('telegram:expiry-reminders')->assertSuccessful();
        $old = TelegramDelivery::query()->sole();

        $assignment->update(['expires_at' => now()->addDays(2)]);
        $this->assertSame('cancelled', app(TelegramDeliveryService::class)->send($old->id)['outcome']);
        $this->assertSame('expiry_changed', $old->fresh()->error_code);
        Http::assertNothingSent();

        $this->artisan('telegram:expiry-reminders')->expectsOutput('Telegram expiry reminders: 1 created.')->assertSuccessful();
        $new = TelegramDelivery::query()->whereKeyNot($old->id)->sole();
        $this->assertSame('sent', app(TelegramDeliveryService::class)->send($new->id)['outcome']);
    }

    public function test_expiry_reminders_are_opt_in_and_require_a_current_deadline(): void
    {
        $off = $this->assignment(enabled: null);
        $this->assignment(['expires_at' => null]);
        $this->assignment(['expires_at' => now()]);
        $this->assignment(['revoked_at' => now()]);
        $this->assignment(active: false);
        $binding = $off->member->telegramBinding;
        $this->assertFalse($binding->expiry_reminders_enabled);

        $this->artisan('telegram:expiry-reminders')->expectsOutput('Telegram expiry reminders: 0 created.')->assertSuccessful();
        $this->signIn($off->member)->get(route('telegram.show'))->assertOk()->assertSee('套餐到期提醒');
        $this->patch(route('telegram.preferences'), [
            'daily' => '0', 'announcement' => '0', 'expiry_reminders' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertTrue($binding->fresh()->expiry_reminders_enabled);
        $this->artisan('telegram:expiry-reminders')->expectsOutput('Telegram expiry reminders: 1 created.')->assertSuccessful();
        $this->patch(route('telegram.preferences'), [
            'daily' => '0', 'announcement' => '0', 'expiry_reminders' => '0',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, TelegramDelivery::query()->sole()->status);
    }

    private function assignment(array $overrides = [], ?bool $enabled = true, bool $active = true): MemberAssignment
    {
        $member = User::factory()->create(['is_active' => $active]);
        TelegramBinding::create([
            'user_id' => $member->id, 'chat_id' => 700000 + $member->id, 'telegram_user_id' => 900000 + $member->id,
            'daily_enabled' => false, 'announcement_enabled' => false,
            ...($enabled === null ? [] : ['expiry_reminders_enabled' => $enabled]),
        ]);
        $plan = Plan::create([
            'name' => '到期测试 '.$member->id, 'quota_gib' => null,
            'reset_mode' => ResetMode::Never, 'is_active' => true,
        ]);
        $assignment = MemberAssignment::create([
            'user_id' => $member->id, 'plan_id' => $plan->id, 'assigned_at' => now()->subWeek(), 'expires_at' => now()->addDay(),
        ]);
        $assignment->forceFill($overrides)->save();

        return $assignment;
    }
}
