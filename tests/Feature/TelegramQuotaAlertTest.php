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
use App\Services\MemberAssignmentService;
use App\Services\Telegram\TelegramDeliveryService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TelegramQuotaAlertTest extends TestCase
{
    use RefreshDatabase;

    private const int GIB = MemberAssignment::BYTES_PER_GIB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-08 08:00:00', 'UTC'));
        config(['telegram.enabled' => true]);
        TelegramSetting::current()->forceFill([
            'bot_id' => 9000000001, 'bot_username' => 'test_bot',
            'token' => '9000000001:TEST-token', 'is_enabled' => true,
        ])->save();

        Queue::fake();
        Http::preventStrayRequests();
        Http::fake(['https://api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 123]])]);
    }

    public function test_queue_and_worker_send_each_tier_once_below_ten_percent_and_at_exhaustion(): void
    {
        $binding = $this->binding();
        $assignment = $this->assignment($binding, used: 9 * self::GIB);

        $this->artisan('telegram:quota-alerts')->expectsOutput('Telegram quota alerts: 0 created.')->assertSuccessful();
        Queue::assertNothingPushed();

        $assignment->forceFill(['download_bytes' => 9 * self::GIB + 1])->save();

        $this->artisan('telegram:quota-alerts')->expectsOutput('Telegram quota alerts: 1 created.')->assertSuccessful();
        $this->artisan('telegram:quota-alerts')->expectsOutput('Telegram quota alerts: 0 created.')->assertSuccessful();
        $low = TelegramDelivery::query()->where('kind', TelegramDelivery::KIND_QUOTA_ALERT)->sole();
        $this->assertSame($binding->id, $low->binding_id);
        $this->assertStringContainsString('剩余低于 10%', $low->text);
        $this->assertStringContainsString('下次重置：2027-01-01 00:00', $low->text);
        $this->assertStringContainsString(url('/usage'), $low->text);
        $this->assertSame('sent', app(TelegramDeliveryService::class)->send($low->id)['outcome']);
        $this->assertSame('skip', app(TelegramDeliveryService::class)->send($low->id)['outcome']);
        Http::assertSent(fn (Request $request) => $request['chat_id'] === $binding->chat_id && $request['text'] === $low->text);

        $assignment->forceFill(['next_reset_at' => $assignment->next_reset_at->addMonth()])->save();
        $this->artisan('telegram:quota-alerts')->expectsOutput('Telegram quota alerts: 0 created.')->assertSuccessful();

        $this->travel(2)->seconds();
        $assignment->forceFill(['download_bytes' => 10 * self::GIB])->save();
        $this->artisan('telegram:quota-alerts')->expectsOutput('Telegram quota alerts: 1 created.')->assertSuccessful();
        $this->artisan('telegram:quota-alerts')->expectsOutput('Telegram quota alerts: 0 created.')->assertSuccessful();
        $exhausted = TelegramDelivery::query()->whereKeyNot($low->id)->sole();
        $this->assertStringContainsString('流量额度已用尽', $exhausted->text);
        $this->assertStringContainsString('当前剩余：0.00 GiB / 10.00 GiB', $exhausted->text);
        $this->assertSame('sent', app(TelegramDeliveryService::class)->send($exhausted->id)['outcome']);
        Queue::assertPushed(SendTelegramMessage::class, 2);
        Http::assertSentCount(2);
    }

    public function test_a_real_quota_reset_starts_a_new_cycle_and_invalidates_stale_pending_alerts(): void
    {
        $binding = $this->binding();
        $assignment = $this->assignment($binding);
        $this->artisan('telegram:quota-alerts')->assertSuccessful();
        $old = TelegramDelivery::query()->sole();
        $this->assertStringContainsString('0.50 GiB / 10.00 GiB', $old->text);

        $operator = User::factory()->admin()->create();
        $this->assertNotNull(app(MemberAssignmentService::class)->resetUsage($operator, $binding->user));
        $assignment->refresh()->forceFill(['download_bytes' => 9 * self::GIB + intdiv(self::GIB, 2)])->save();
        $this->assertSame('cancelled', app(TelegramDeliveryService::class)->send($old->id)['outcome']);
        $this->assertSame('quota_changed', $old->fresh()->error_code);
        Http::assertNothingSent();

        $this->artisan('telegram:quota-alerts')->expectsOutput('Telegram quota alerts: 1 created.')->assertSuccessful();
        $this->artisan('telegram:quota-alerts')->expectsOutput('Telegram quota alerts: 0 created.')->assertSuccessful();
        $new = TelegramDelivery::query()->whereKeyNot($old->id)->sole();
        $this->assertSame('sent', app(TelegramDeliveryService::class)->send($new->id)['outcome']);
        Http::assertSentCount(1);
    }

    public function test_the_worker_discards_a_pending_low_alert_when_the_quota_has_run_out(): void
    {
        $assignment = $this->assignment($this->binding());
        $this->artisan('telegram:quota-alerts')->assertSuccessful();
        $low = TelegramDelivery::query()->sole();

        $assignment->forceFill(['download_bytes' => 10 * self::GIB + 1])->save();
        $this->assertSame('cancelled', app(TelegramDeliveryService::class)->send($low->id)['outcome']);
        Http::assertNothingSent();

        $this->artisan('telegram:quota-alerts')->expectsOutput('Telegram quota alerts: 1 created.')->assertSuccessful();
        $exhausted = TelegramDelivery::query()->whereKeyNot($low->id)->sole();
        $this->assertStringContainsString('流量额度已用尽', $exhausted->text);
    }

    public function test_only_opted_in_members_with_current_finite_quotas_are_eligible(): void
    {
        $this->assignment($this->binding(false));
        $this->assignment($this->binding(active: false));
        $this->assignment($this->binding(), quota: null);
        $this->assignment($this->binding(), overrides: ['expires_at' => now()]);
        $this->assignment($this->binding(), overrides: ['revoked_at' => now()]);
        $this->assignment($this->binding(), overrides: ['next_reset_at' => now()]);
        $this->binding();

        $this->artisan('telegram:quota-alerts')->expectsOutput('Telegram quota alerts: 0 created.')->assertSuccessful();

        $this->assignment($this->binding());
        config(['telegram.enabled' => false]);
        $this->artisan('telegram:quota-alerts')->expectsOutput('Telegram quota alerts: 0 created.')->assertSuccessful();
        $this->assertDatabaseCount('telegram_deliveries', 0);
    }

    private function binding(bool $alerts = true, bool $active = true): TelegramBinding
    {
        $member = User::factory()->create(['is_active' => $active]);

        return TelegramBinding::create([
            'user_id' => $member->id, 'chat_id' => 700000 + $member->id, 'telegram_user_id' => 900000 + $member->id,
            'daily_enabled' => false, 'announcement_enabled' => false, 'quota_alerts_enabled' => $alerts,
        ]);
    }

    private function assignment(TelegramBinding $binding, ?int $quota = 10, ?int $used = null, array $overrides = []): MemberAssignment
    {
        $plan = Plan::create([
            'name' => '测试套餐 '.$binding->id, 'quota_gib' => $quota,
            'reset_mode' => ResetMode::MonthlyFirstDay, 'is_active' => true,
        ]);
        $assignment = MemberAssignment::create([
            'user_id' => $binding->user_id, 'plan_id' => $plan->id, 'assigned_at' => now()->subMonth(),
        ]);
        $assignment->forceFill([
            'download_bytes' => $used ?? 9 * self::GIB + intdiv(self::GIB, 2),
            'next_reset_at' => CarbonImmutable::parse('2026-12-31 16:00:00', 'UTC'),
            ...$overrides,
        ])->save();

        return $assignment;
    }
}
