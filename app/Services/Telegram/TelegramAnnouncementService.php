<?php

namespace App\Services\Telegram;

use App\Models\Announcement;
use App\Models\AnnouncementOperation;
use App\Models\TelegramBinding;
use App\Models\TelegramChat;
use App\Models\TelegramDelivery;
use App\Models\TelegramSetting;

/**
 * Turns one announcement publication operation into immutable plain-text
 * delivery snapshots. Editing or republishing never rewrites old snapshots.
 */
class TelegramAnnouncementService
{
    public const int MAX_LENGTH = 1000;

    public function preview(Announcement $announcement): string
    {
        $title = trim($announcement->title) !== '' ? trim($announcement->title) : '未命名公告';
        $body = trim(str_replace(["\r\n", "\r"], "\n", $announcement->body));
        $url = route('announcements.index').'#announcement-'.$announcement->id;
        $head = "nanmonee 公告\n\n".$title."\n\n";
        $tail = "\n\n查看详情：".$url;
        $budget = self::MAX_LENGTH - mb_strlen($head) - mb_strlen($tail);

        if ($budget < 1) {
            return mb_substr($head.$tail, 0, self::MAX_LENGTH);
        }

        $summary = $body !== '' ? $body : '（无正文）';
        if (mb_strlen($summary) > $budget) {
            $summary = mb_substr($summary, 0, max(0, $budget - 1)).'…';
        }

        return $head.$summary.$tail;
    }

    public function selectedTarget(): ?TelegramChat
    {
        $settings = TelegramSetting::current();
        if ($settings->announcement_chat_id === null) {
            return null;
        }

        return TelegramChat::query()->where('chat_id', $settings->announcement_chat_id)->first();
    }

    public function targetAvailable(): bool
    {
        $settings = TelegramSetting::current();
        if (! config('telegram.enabled') || ! $settings->is_enabled || ! $settings->hasToken()) {
            return false;
        }

        $chat = $this->selectedTarget();

        return $chat !== null && $chat->isUsable();
    }

    /**
     * @return array{members: int, target: int}
     */
    public function createDeliveries(Announcement $announcement, AnnouncementOperation $operation, bool $members, bool $target): array
    {
        $settings = TelegramSetting::current();
        if (! config('telegram.enabled') || ! $settings->is_enabled || ! $settings->hasToken() || ! $settings->isVerified()) {
            return ['members' => 0, 'target' => 0];
        }

        // A new publication event supersedes any pending task from an older one.
        TelegramDelivery::query()
            ->where('announcement_id', $announcement->id)
            ->where('announcement_operation_id', '!=', $operation->id)
            ->whereIn('status', [TelegramDelivery::STATUS_PENDING, TelegramDelivery::STATUS_SENDING])
            ->update([
                'status' => TelegramDelivery::STATUS_CANCELLED,
                'error_code' => 'superseded',
                'updated_at' => now(),
            ]);

        $text = $this->preview($announcement);
        $createdMembers = 0;
        $createdTarget = 0;
        $deliveryService = app(TelegramDeliveryService::class);

        if ($members) {
            TelegramBinding::query()
                ->with('user')
                ->where('announcement_enabled', true)
                ->chunkById(200, function ($bindings) use ($announcement, $operation, $settings, $text, $deliveryService, &$createdMembers): void {
                    foreach ($bindings as $binding) {
                        if ($binding->user === null || ! $binding->user->is_active) {
                            continue;
                        }

                        $delivery = TelegramDelivery::query()->firstOrCreate(
                            ['dedupe_key' => 'announcement:'.$operation->id.':member:'.$binding->id],
                            [
                                'bot_id' => $settings->bot_id,
                                'kind' => TelegramDelivery::KIND_ANNOUNCEMENT,
                                'chat_id' => $binding->chat_id,
                                'binding_id' => $binding->id,
                                'binding_version' => $binding->version,
                                'setting_version' => $settings->version,
                                'announcement_id' => $announcement->id,
                                'announcement_operation_id' => $operation->id,
                                'text' => $text,
                                'status' => TelegramDelivery::STATUS_PENDING,
                            ],
                        );

                        if (! $delivery->wasRecentlyCreated) {
                            continue;
                        }

                        $createdMembers++;
                        $deliveryService->enqueue($delivery);
                    }
                });
        }

        if ($target) {
            $chat = $this->selectedTarget();
            if ($chat !== null && $chat->isUsable()) {
                $delivery = TelegramDelivery::query()->firstOrCreate(
                    ['dedupe_key' => 'announcement:'.$operation->id.':target:'.$chat->chat_id],
                    [
                        'bot_id' => $settings->bot_id,
                        'kind' => TelegramDelivery::KIND_ANNOUNCEMENT,
                        'chat_id' => $chat->chat_id,
                        'binding_id' => null,
                        'binding_version' => null,
                        'setting_version' => $settings->version,
                        'announcement_id' => $announcement->id,
                        'announcement_operation_id' => $operation->id,
                        'text' => $text,
                        'status' => TelegramDelivery::STATUS_PENDING,
                    ],
                );

                if ($delivery->wasRecentlyCreated) {
                    $createdTarget = 1;
                    $deliveryService->enqueue($delivery);
                }
            }
        }

        return ['members' => $createdMembers, 'target' => $createdTarget];
    }

    public function cancelPending(Announcement $announcement, string $code): int
    {
        return TelegramDelivery::query()
            ->where('announcement_id', $announcement->id)
            ->whereIn('status', [TelegramDelivery::STATUS_PENDING, TelegramDelivery::STATUS_SENDING])
            ->update([
                'status' => TelegramDelivery::STATUS_CANCELLED,
                'error_code' => $code,
                'updated_at' => now(),
            ]);
    }
}
