<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\AnnouncementOperation;
use App\Models\TelegramBinding;
use App\Models\TelegramChat;
use App\Models\TelegramDelivery;
use App\Models\TelegramSetting;
use App\Models\User;
use App\Services\Telegram\TelegramAnnouncementService;
use App\Services\Telegram\TelegramDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TelegramAnnouncementTest extends TestCase
{
    use RefreshDatabase;

    private const int BOT_ID = 9000000001;

    private const int TARGET_ID = -1000000000001;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        config(['telegram.enabled' => true]);
    }

    public function test_publishing_can_push_to_subscribed_members_and_the_selected_target(): void
    {
        $this->settings();
        $this->selectedTarget();
        $member = User::factory()->create();
        $this->binding($member);
        $quiet = User::factory()->create();
        $this->binding($quiet, announcement: false);
        $inactive = User::factory()->create(['is_active' => false]);
        $this->binding($inactive);
        $announcement = $this->announcement();

        $this->signIn(User::factory()->admin()->create())
            ->patch(route('announcements.publication', $announcement), [
                'is_published' => '1', 'push_members' => '1', 'push_target' => '1',
            ])
            ->assertRedirect(route('announcements.edit', $announcement))
            ->assertSessionHasNoErrors();

        $this->assertTrue($announcement->fresh()->is_published);
        $deliveries = TelegramDelivery::query()->where('kind', TelegramDelivery::KIND_ANNOUNCEMENT)->orderBy('id')->get();
        $this->assertCount(2, $deliveries);
        $memberDelivery = $deliveries->first(fn (TelegramDelivery $delivery) => $delivery->binding_id !== null);
        $targetDelivery = $deliveries->first(fn (TelegramDelivery $delivery) => $delivery->binding_id === null);
        $this->assertSame($member->id, TelegramBinding::findOrFail($memberDelivery->binding_id)->user_id);
        $this->assertSame(self::TARGET_ID, $targetDelivery->chat_id);
        $this->assertSame($announcement->id, $memberDelivery->announcement_id);
        $this->assertSame(AnnouncementOperation::query()->latest('id')->value('id'), $memberDelivery->announcement_operation_id);
        $this->assertStringContainsString('测试公告', $memberDelivery->text);
        $this->assertStringContainsString('公告正文', $memberDelivery->text);
        $this->assertStringContainsString(route('announcements.index'), $memberDelivery->text);
        $this->assertLessThanOrEqual(TelegramAnnouncementService::MAX_LENGTH, mb_strlen($memberDelivery->text));
        Queue::assertPushed(\App\Jobs\SendTelegramMessage::class, 2);
    }

    public function test_publishing_without_options_does_not_create_telegram_deliveries(): void
    {
        $this->settings();
        $this->selectedTarget();
        $this->binding(User::factory()->create());
        $announcement = $this->announcement();

        $this->signIn(User::factory()->admin()->create())
            ->patch(route('announcements.publication', $announcement), ['is_published' => '1'])
            ->assertSessionHasNoErrors();

        $this->assertTrue($announcement->fresh()->is_published);
        $this->assertDatabaseCount('telegram_deliveries', 0);
    }

    public function test_the_preview_is_plain_text_and_capped_at_one_thousand_characters(): void
    {
        $this->settings();
        $announcement = Announcement::create([
            'title' => str_repeat('标题', 60),
            'body' => str_repeat('很长的正文', 2000),
            'is_published' => false,
        ]);

        $text = $this->app->make(TelegramAnnouncementService::class)->preview($announcement);

        $this->assertLessThanOrEqual(1000, mb_strlen($text));
        $this->assertStringContainsString('…', $text);
        $this->assertStringContainsString(route('announcements.index'), $text);
        $this->assertStringNotContainsString('<script', $text);
    }

    public function test_republishing_an_already_published_announcement_does_not_duplicate_deliveries(): void
    {
        $this->settings();
        $this->selectedTarget();
        $this->binding(User::factory()->create());
        $announcement = $this->announcement();
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);

        $this->patch(route('announcements.publication', $announcement), [
            'is_published' => '1', 'push_members' => '1', 'push_target' => '1',
        ])->assertSessionHasNoErrors();
        $count = TelegramDelivery::query()->count();
        $operations = AnnouncementOperation::query()->count();

        $this->patch(route('announcements.publication', $announcement), [
            'is_published' => '1', 'push_members' => '1', 'push_target' => '1',
        ])->assertSessionHasNoErrors();

        $this->assertSame($count, TelegramDelivery::query()->count());
        $this->assertSame($operations, AnnouncementOperation::query()->count());
    }

    public function test_editing_a_published_announcement_does_not_append_a_push(): void
    {
        $this->settings();
        $this->selectedTarget();
        $this->binding(User::factory()->create());
        $announcement = $this->announcement();
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);
        $this->patch(route('announcements.publication', $announcement), ['is_published' => '1', 'push_members' => '1'])
            ->assertSessionHasNoErrors();
        $text = TelegramDelivery::query()->sole()->text;

        $this->put(route('announcements.update', $announcement), ['title' => '修改后的标题', 'body' => '修改后的正文'])
            ->assertSessionHasNoErrors();

        $this->assertSame($text, TelegramDelivery::query()->sole()->text);
        $this->assertSame('修改后的标题', $announcement->fresh()->title);
        $this->assertDatabaseCount('telegram_deliveries', 1);
    }

    public function test_withdrawing_cancels_pending_deliveries_and_keeps_sent_ones(): void
    {
        $this->settings();
        $this->selectedTarget();
        $this->binding(User::factory()->create());
        $announcement = $this->announcement();
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);
        $this->patch(route('announcements.publication', $announcement), ['is_published' => '1', 'push_members' => '1'])
            ->assertSessionHasNoErrors();
        $pending = TelegramDelivery::query()->sole();
        $sent = TelegramDelivery::query()->create([
            'bot_id' => self::BOT_ID, 'kind' => TelegramDelivery::KIND_ANNOUNCEMENT,
            'dedupe_key' => 'sent:test', 'chat_id' => 123, 'announcement_id' => $announcement->id,
            'text' => '已发送', 'status' => TelegramDelivery::STATUS_SENT,
        ]);

        $this->patch(route('announcements.publication', $announcement), ['is_published' => '0'])
            ->assertSessionHasNoErrors();

        $this->assertFalse($announcement->fresh()->is_published);
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $pending->fresh()->status);
        $this->assertSame('announcement_withdrawn', $pending->fresh()->error_code);
        $this->assertSame(TelegramDelivery::STATUS_SENT, $sent->fresh()->status);
    }

    public function test_republishing_uses_a_new_operation_and_leaves_the_old_event_cancelled(): void
    {
        $this->settings();
        $this->selectedTarget();
        $this->binding(User::factory()->create());
        $announcement = $this->announcement();
        $admin = User::factory()->admin()->create();
        $this->signIn($admin);
        $this->patch(route('announcements.publication', $announcement), ['is_published' => '1', 'push_members' => '1']);
        $old = TelegramDelivery::query()->sole();
        $this->patch(route('announcements.publication', $announcement), ['is_published' => '0']);

        $this->patch(route('announcements.publication', $announcement), ['is_published' => '1', 'push_members' => '1'])
            ->assertSessionHasNoErrors();

        $deliveries = TelegramDelivery::query()->orderBy('id')->get();
        $this->assertCount(2, $deliveries);
        $this->assertSame(TelegramDelivery::STATUS_CANCELLED, $old->fresh()->status);
        $this->assertNotSame($old->announcement_operation_id, $deliveries->last()->announcement_operation_id);
        $this->assertSame(TelegramDelivery::STATUS_PENDING, $deliveries->last()->status);
    }

    public function test_the_edit_page_shows_target_and_preview_before_publishing(): void
    {
        $this->settings();
        $this->selectedTarget();
        $announcement = $this->announcement();

        $this->signIn(User::factory()->admin()->create())
            ->get(route('announcements.edit', $announcement))
            ->assertOk()
            ->assertSee('发布时推送')
            ->assertSee('推送给已订阅成员')
            ->assertSee('测试群')
            ->assertSee('超级群')
            ->assertSee('公告正文第一行')
            ->assertSee('可能对站外可见');
    }

    public function test_a_target_push_is_rejected_when_no_usable_target_is_selected(): void
    {
        $this->settings();
        $announcement = $this->announcement();
        $admin = User::factory()->admin()->create();

        $this->signIn($admin)
            ->patch(route('announcements.publication', $announcement), ['is_published' => '1', 'push_target' => '1'])
            ->assertSessionHasErrors('push_target');

        $this->assertFalse($announcement->fresh()->is_published);
        $this->assertDatabaseCount('telegram_deliveries', 0);
    }

    public function test_a_disabled_telegram_service_generates_no_push_records(): void
    {
        $this->settings();
        $this->selectedTarget();
        $this->binding(User::factory()->create());
        $announcement = $this->announcement();
        config(['telegram.enabled' => false]);

        $this->signIn(User::factory()->admin()->create())
            ->patch(route('announcements.publication', $announcement), ['is_published' => '1', 'push_members' => '1'])
            ->assertSessionHasNoErrors();

        $this->assertTrue($announcement->fresh()->is_published);
        $this->assertDatabaseCount('telegram_deliveries', 0);
    }

    public function test_the_published_target_delivery_is_sent_as_plain_text_without_a_preview(): void
    {
        $this->settings();
        $this->selectedTarget();
        $announcement = $this->announcement();
        $this->signIn(User::factory()->admin()->create());
        $this->patch(route('announcements.publication', $announcement), ['is_published' => '1', 'push_target' => '1'])
            ->assertSessionHasNoErrors();
        $delivery = TelegramDelivery::query()->sole();
        Http::fake(['*' => Http::response(['ok' => true, 'result' => ['message_id' => 77]])]);

        $result = $this->app->make(TelegramDeliveryService::class)->send($delivery->id);

        $this->assertSame('sent', $result['outcome']);
        $this->assertSame(TelegramDelivery::STATUS_SENT, $delivery->fresh()->status);
        $this->assertSame(77, $delivery->fresh()->telegram_message_id);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/sendMessage')
            && $request['chat_id'] === self::TARGET_ID
            && $request['disable_web_page_preview'] === true
            && ! isset($request['parse_mode']));
    }

    private function announcement(): Announcement
    {
        return Announcement::create([
            'title' => '测试公告',
            'body' => "公告正文第一行\n公告正文第二行",
            'is_published' => false,
        ]);
    }

    private function settings(): TelegramSetting
    {
        $settings = TelegramSetting::current();
        $settings->forceFill([
            'token' => '9000000001:TEST-token', 'bot_id' => self::BOT_ID, 'bot_username' => 'test_bot',
            'is_enabled' => true, 'verified_at' => now(), 'version' => 1,
        ])->save();

        return $settings->fresh();
    }

    private function selectedTarget(): TelegramChat
    {
        $chat = TelegramChat::query()->create([
            'chat_id' => self::TARGET_ID, 'type' => TelegramChat::TYPE_SUPERGROUP,
            'title' => '测试群', 'bot_status' => TelegramChat::STATUS_ADMINISTRATOR, 'source' => 'manual',
        ]);
        $settings = TelegramSetting::current();
        $settings->forceFill([
            'announcement_chat_id' => self::TARGET_ID,
            'announcement_chat_title' => '测试群',
            'announcement_chat_type' => TelegramChat::TYPE_SUPERGROUP,
        ])->save();

        return $chat;
    }

    private function binding(User $member, bool $announcement = true): TelegramBinding
    {
        return TelegramBinding::query()->create([
            'user_id' => $member->id, 'telegram_user_id' => 800000 + $member->id,
            'chat_id' => 600000 + $member->id, 'daily_enabled' => false,
            'announcement_enabled' => $announcement, 'version' => 1,
        ]);
    }
}
