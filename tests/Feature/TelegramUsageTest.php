<?php

namespace Tests\Feature;

use App\Enums\ResetMode;
use App\Jobs\SendTelegramMessage;
use App\Models\MemberAssignment;
use App\Models\Node;
use App\Models\Plan;
use App\Models\SiteResetSetting;
use App\Models\TelegramBinding;
use App\Models\TelegramDelivery;
use App\Models\TelegramSetting;
use App\Models\TrafficDailyUsage;
use App\Models\User;
use App\Services\Telegram\TelegramDailyReportService;
use App\Services\Telegram\TelegramUsageService;
use App\Services\Telegram\TelegramWebhookHandler;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TelegramUsageTest extends TestCase
{
    use RefreshDatabase;

    private const int BOT_ID = 9000000001;

    private const int CHAT_ID = 777000222;

    private Node $node;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-03 00:00:00', 'Asia/Singapore'));
        Queue::fake();
        config(['telegram.enabled' => true]);
        $this->node = $this->makeNode([
            'name' => '测试节点', 'port' => 443, 'server_name' => 'example.com',
            'handshake_address' => 'example.com', 'handshake_port' => 443, 'sort_order' => 0, 'is_active' => true,
        ], $this->makeVps(['public_address' => '127.0.0.1']));
    }

    public function test_usage_reports_today_and_the_current_period_for_the_sender_only(): void
    {
        $settings = $this->settings();
        $member = $this->member();
        $this->assignment($member, upload: 3, download: 5, nextReset: '2026-12-01 00:00:00');
        $binding = $this->binding($member);
        $other = $this->member();
        $this->assignment($other, quota: 500, upload: 100, download: 100);
        $this->day($member, '2026-11-03', 1, 0.5);
        $this->day($other, '2026-11-03', 250, 250);

        $this->webhook('/usage', $binding->chat_id);

        $text = $this->lastReply();
        $this->assertStringContainsString('今日已用：1.50 GiB', $text);
        $this->assertStringContainsString('当前周期已用：8.00 GiB', $text);
        $this->assertStringContainsString('当前剩余：52.00 GiB / 60.00 GiB', $text);
        $this->assertStringContainsString('权益状态：分配有效', $text);
        $this->assertStringContainsString('下次重置：2026-12-01', $text);
        $this->assertStringContainsString('Asia/Singapore', $text);
        $this->assertStringNotContainsString('500.00', $text);
        $this->assertStringNotContainsString('250.00', $text);
        $this->assertSame($settings->bot_id, TelegramDelivery::query()->latest('id')->value('bot_id'));
    }

    public function test_usage_ignores_arguments_and_requires_a_binding(): void
    {
        $this->settings();
        $this->webhook('/usage 999999', self::CHAT_ID);

        $this->assertStringContainsString('尚未绑定账号', $this->lastReply());
        $this->assertStringNotContainsString('当前剩余', $this->lastReply());
    }

    public function test_an_inactive_account_cannot_query_usage(): void
    {
        $this->settings();
        $member = $this->member(['is_active' => false]);
        $this->assignment($member);
        $binding = $this->binding($member);

        $this->webhook('/usage', $binding->chat_id);

        $this->assertStringContainsString('账号已停用', $this->lastReply());
        $this->assertStringNotContainsString('当前剩余', $this->lastReply());
    }

    public function test_the_latest_due_daily_report_is_created_once_per_binding(): void
    {
        $this->settings();
        $member = $this->member();
        $this->assignment($member, upload: 1, download: 2);
        $binding = $this->binding($member);
        $this->day($member, '2026-11-02', 1, 2);

        $result = $this->app->make(TelegramDailyReportService::class)->run();

        $this->assertSame('2026-11-02', $result['report_date']);
        $this->assertSame(1, $result['created']);
        $delivery = TelegramDelivery::query()->where('kind', TelegramDelivery::KIND_DAILY)->sole();
        $this->assertSame($binding->id, $delivery->binding_id);
        $this->assertSame('2026-11-02', $delivery->report_date);
        $this->assertSame(TelegramDelivery::STATUS_PENDING, $delivery->status);
        $this->assertStringContainsString('昨日合计：3.00 GiB', $delivery->text);
        $this->assertStringContainsString('当前周期已用：3.00 GiB', $delivery->text);
        $this->assertStringContainsString('当前剩余：57.00 GiB / 60.00 GiB', $delivery->text);
        Queue::assertPushed(SendTelegramMessage::class, 1);

        $again = $this->app->make(TelegramDailyReportService::class)->run();
        $this->assertSame(0, $again['created']);
        $this->assertSame(1, TelegramDelivery::query()->where('kind', TelegramDelivery::KIND_DAILY)->count());
    }

    public function test_the_default_daily_report_time_is_midnight_in_the_site_timezone(): void
    {
        $this->assertSame('00:00', TelegramSetting::current()->daily_report_time);
    }

    public function test_the_daily_report_is_not_created_before_the_configured_time(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-03 08:59:00', 'Asia/Singapore'));
        $this->settings(['daily_report_time' => '09:00']);
        $member = $this->member();
        $this->binding($member);

        $result = $this->app->make(TelegramDailyReportService::class)->run();

        $this->assertTrue($result['skipped']);
        $this->assertDatabaseCount('telegram_deliveries', 0);
    }

    public function test_the_daily_report_is_not_created_when_the_service_is_disabled(): void
    {
        $this->settings(['is_enabled' => false]);
        $member = $this->member();
        $this->binding($member);

        $result = $this->app->make(TelegramDailyReportService::class)->run();

        $this->assertTrue($result['skipped']);
        $this->assertDatabaseCount('telegram_deliveries', 0);
    }

    public function test_disabled_and_inactive_bindings_are_skipped_and_older_pending_reports_are_cancelled(): void
    {
        $this->settings();
        $active = $this->member();
        $this->binding($active);
        $inactive = $this->member(['is_active' => false]);
        $this->binding($inactive);
        $off = $this->member();
        $this->binding($off, daily: false);

        $old = TelegramDelivery::query()->create([
            'bot_id' => self::BOT_ID, 'kind' => TelegramDelivery::KIND_DAILY,
            'dedupe_key' => 'daily:'.self::BOT_ID.':1:2026-11-01',
            'chat_id' => self::CHAT_ID, 'report_date' => '2026-11-01',
            'setting_version' => TelegramSetting::current()->version,
            'text' => '旧日报', 'status' => TelegramDelivery::STATUS_PENDING,
        ]);

        $result = $this->app->make(TelegramDailyReportService::class)->run();

        $this->assertSame(1, $result['created']);
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $old->fresh()->status);
        $this->assertSame('superseded', $old->fresh()->error_code);
        $this->assertDatabaseCount('telegram_deliveries', 2);
    }

    public function test_a_binding_created_after_the_report_day_is_not_backfilled(): void
    {
        $this->settings();
        $member = $this->member();
        $this->binding($member, createdAt: '2026-11-03 08:00:00');

        $result = $this->app->make(TelegramDailyReportService::class)->run();

        $this->assertSame(0, $result['created']);
        $this->assertDatabaseCount('telegram_deliveries', 0);
    }

    public function test_no_assignment_and_unlimited_quotas_are_not_reported_as_zero(): void
    {
        $settings = $this->settings();
        $usage = $this->app->make(TelegramUsageService::class);
        $site = SiteResetSetting::findOrFail(1);
        $noAssignment = $this->member();
        $this->binding($noAssignment);
        $noText = $usage->dailyText($noAssignment->telegramBinding, CarbonImmutable::parse('2026-11-02'), $site);
        $this->assertStringContainsString('权益状态：未分配套餐', $noText);
        $this->assertStringContainsString('当前剩余：—', $noText);

        $unlimited = $this->member();
        $this->assignment($unlimited, quota: null, upload: 3, download: 4);
        $this->binding($unlimited);
        $text = $usage->dailyText($unlimited->telegramBinding, CarbonImmutable::parse('2026-11-02'), $site);
        $this->assertStringContainsString('权益状态：分配有效', $text);
        $this->assertStringContainsString('当前剩余：不限流量', $text);
        $this->assertStringContainsString('当前周期已用：7.00 GiB', $text);
    }

    public function test_expired_revoked_over_quota_and_small_remainders_keep_their_real_state(): void
    {
        $usage = $this->app->make(TelegramUsageService::class);
        $site = SiteResetSetting::findOrFail(1);

        $expired = $this->member();
        $this->assignment($expired, expiresAt: '2026-11-01 00:00:00');
        $this->binding($expired);
        $this->assertStringContainsString('权益状态：分配已到期', $usage->dailyText($expired->telegramBinding, CarbonImmutable::parse('2026-11-02'), $site));

        $revoked = $this->member();
        $this->assignment($revoked, revokedAt: '2026-11-01 00:00:00');
        $this->binding($revoked);
        $this->assertStringContainsString('权益状态：分配已撤销', $usage->dailyText($revoked->telegramBinding, CarbonImmutable::parse('2026-11-02'), $site));

        $over = $this->member();
        $this->assignment($over, quota: 10, upload: 8, download: 3);
        $this->binding($over);
        $overText = $usage->dailyText($over->telegramBinding, CarbonImmutable::parse('2026-11-02'), $site);
        $this->assertStringContainsString('权益状态：流量已超额', $overText);
        $this->assertStringContainsString('当前剩余：0.00 GiB / 10.00 GiB', $overText);

        $small = $this->member();
        $this->assignment($small, quota: 1, upload: 1, download: 0, usedOverride: MemberAssignment::BYTES_PER_GIB - 123);
        $this->binding($small);
        $smallText = $usage->dailyText($small->telegramBinding, CarbonImmutable::parse('2026-11-02'), $site);
        $this->assertStringContainsString('当前剩余：0.00 GiB（123 字节） / 1.00 GiB', $smallText);
    }

    public function test_the_report_date_uses_the_site_timezone_across_a_dst_boundary(): void
    {
        SiteResetSetting::findOrFail(1)->forceFill(['business_timezone' => 'America/New_York'])->save();
        $this->travelTo(CarbonImmutable::parse('2026-11-02 00:00:00', 'America/New_York'));
        $this->settings();
        $member = $this->member();
        $this->binding($member, createdAt: '2026-10-31 00:00:00');
        $this->day($member, '2026-11-01', 2, 1);

        $result = $this->app->make(TelegramDailyReportService::class)->run();

        $this->assertSame('2026-11-01', $result['report_date']);
        $this->assertStringContainsString('业务日期：2026-11-01（America/New_York）', TelegramDelivery::query()->sole()->text);
    }

    public function test_only_admins_can_change_the_daily_report_time(): void
    {
        $this->settings();
        $admin = User::factory()->admin()->create();
        $this->signIn($admin)->patch(route('settings.telegram.schedule.update'), ['daily_report_time' => '08:30'])
            ->assertRedirect(route('settings.telegram.edit'))->assertSessionHasNoErrors();
        $this->assertSame('08:30', TelegramSetting::current()->daily_report_time);

        $this->patch(route('settings.telegram.schedule.update'), ['daily_report_time' => '25:00'])
            ->assertSessionHasErrors('daily_report_time');

        $this->signIn(User::factory()->create())
            ->patch(route('settings.telegram.schedule.update'), ['daily_report_time' => '08:30'])
            ->assertForbidden();
    }

    private function settings(array $overrides = []): TelegramSetting
    {
        $settings = TelegramSetting::current();
        $settings->forceFill(array_merge([
            'token' => '9000000001:TEST-token',
            'bot_id' => self::BOT_ID,
            'bot_username' => 'test_bot',
            'is_enabled' => true,
            'verified_at' => now(),
        ], $overrides))->save();

        return $settings->fresh();
    }

    private function member(array $overrides = []): User
    {
        return User::factory()->create(array_merge(['is_active' => true], $overrides));
    }

    private function assignment(User $member, ?int $quota = 60, float|int $upload = 3, float|int $download = 5, ?string $nextReset = '2026-12-01 00:00:00', ?string $expiresAt = null, ?string $revokedAt = null, ?int $usedOverride = null): MemberAssignment
    {
        $plan = Plan::create(['name' => '测试套餐', 'quota_gib' => $quota, 'reset_mode' => ResetMode::MonthlyFirstDay, 'is_active' => true]);
        $assignment = MemberAssignment::create([
            'user_id' => $member->id, 'plan_id' => $plan->id,
            'assigned_at' => '2026-10-01 00:00:00', 'expires_at' => $expiresAt,
        ]);
        $assignment->forceFill([
            'upload_bytes' => $usedOverride ?? (int) ($upload * MemberAssignment::BYTES_PER_GIB),
            'download_bytes' => $usedOverride === null ? (int) ($download * MemberAssignment::BYTES_PER_GIB) : 0,
            'next_reset_at' => $nextReset,
            'revoked_at' => $revokedAt,
        ])->save();

        return $assignment->fresh();
    }

    private function binding(User $member, bool $daily = true, string $createdAt = '2026-11-01 00:00:00'): TelegramBinding
    {
        $binding = TelegramBinding::create([
            'user_id' => $member->id, 'telegram_user_id' => 900000 + $member->id,
            'chat_id' => 700000 + $member->id, 'daily_enabled' => $daily, 'announcement_enabled' => true, 'version' => 1,
        ]);
        $binding->forceFill(['created_at' => CarbonImmutable::parse($createdAt, 'UTC')])->save();

        return $binding->fresh();
    }

    private function day(User $member, string $date, float|int $upload, float|int $download): void
    {
        TrafficDailyUsage::query()->create([
            'node_id' => $this->node->id, 'user_id' => $member->id, 'usage_date' => $date,
            'upload_bytes' => (int) ($upload * MemberAssignment::BYTES_PER_GIB),
            'download_bytes' => (int) ($download * MemberAssignment::BYTES_PER_GIB),
        ]);
    }

    private function webhook(string $text, int $chatId): void
    {
        $senderId = TelegramBinding::query()->where('chat_id', $chatId)->value('telegram_user_id') ?? 900001;
        $update = [
            'update_id' => 8001,
            'message' => [
                'message_id' => 1,
                'chat' => ['id' => $chatId, 'type' => 'private'],
                'from' => ['id' => $senderId, 'is_bot' => false, 'first_name' => 'Member'],
                'date' => now()->timestamp,
                'text' => $text,
            ],
        ];
        $this->app->make(TelegramWebhookHandler::class)->handle($update, TelegramSetting::current());
    }

    private function lastReply(): string
    {
        return (string) TelegramDelivery::query()->where('kind', TelegramDelivery::KIND_REPLY)->latest('id')->value('text');
    }
}
