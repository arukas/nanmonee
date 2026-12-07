<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\AnnouncementOperation;
use App\Models\User;
use App\Services\Telegram\TelegramAnnouncementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AnnouncementManagement
{
    public function __construct(private TelegramAnnouncementService $telegram)
    {
    }

    public function create(User $actor, array $data): Announcement
    {
        return DB::transaction(function () use ($actor, $data): Announcement {
            $announcement = Announcement::create([
                ...$data,
                'is_published' => false,
            ]);
            $this->recordOperation($actor, $announcement, 'created');

            return $announcement;
        }, 5);
    }

    public function update(User $actor, Announcement $announcement, array $data): void
    {
        DB::transaction(function () use ($actor, $announcement, $data): void {
            DB::table('announcements')->where('id', $announcement->id)->update(['id' => DB::raw('id')]);
            $announcement->refresh();
            $before = $announcement->only(['title', 'body', 'is_published', 'published_at']);
            $announcement->fill($data);

            if ($announcement->isDirty()) {
                $announcement->save();
                $this->recordOperation($actor, $announcement, 'updated', $before);
            }
        }, 5);
    }

    public function setPublication(User $actor, Announcement $announcement, array $data): array
    {
        $isPublished = (bool) ($data['is_published'] ?? false);
        $pushMembers = (bool) ($data['push_members'] ?? false);
        $pushTarget = (bool) ($data['push_target'] ?? false);

        if ($isPublished && $pushTarget && ! $this->telegram->targetAvailable()) {
            throw ValidationException::withMessages(['push_target' => '当前没有可用的公告目标，请先在 Telegram 设置中核验并选择。']);
        }

        return DB::transaction(function () use ($actor, $announcement, $isPublished, $pushMembers, $pushTarget): array {
            $push = ['members' => 0, 'target' => 0];
            DB::table('announcements')->where('id', $announcement->id)->update(['id' => DB::raw('id')]);
            $announcement->refresh();

            if ($announcement->is_published === $isPublished) {
                return ['is_published' => $isPublished, 'operation_id' => null, 'deliveries' => $push];
            }

            $before = $announcement->only(['title', 'body', 'is_published', 'published_at']);
            $announcement->is_published = $isPublished;

            if ($isPublished) {
                $announcement->published_at = now();
            }

            $announcement->save();
            $operation = $this->recordOperation($actor, $announcement, $isPublished ? 'published' : 'unpublished', $before);

            if ($isPublished) {
                $push = $this->telegram->createDeliveries($announcement, $operation, $pushMembers, $pushTarget);
            } else {
                $this->telegram->cancelPending($announcement, 'announcement_withdrawn');
            }

            return ['is_published' => $isPublished, 'operation_id' => $operation->id, 'deliveries' => $push];
        }, 5);
    }

    private function recordOperation(User $actor, Announcement $announcement, string $action, ?array $before = null): AnnouncementOperation
    {
        return AnnouncementOperation::create([
            'announcement_id' => $announcement->id,
            'actor_id' => $actor->id,
            'action' => $action,
            'values_before' => $before,
            'values_after' => $announcement->only(['title', 'body', 'is_published', 'published_at']),
        ]);
    }
}
