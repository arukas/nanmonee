<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveAnnouncementRequest;
use App\Http\Requests\UpdateAnnouncementPublicationRequest;
use App\Models\Announcement;
use App\Models\AnnouncementOperation;
use App\Models\User;
use App\Services\Telegram\TelegramAnnouncementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AnnouncementController extends Controller
{
    public function index(Request $request): View
    {
        $query = Announcement::query();

        if ($request->user()->is_admin) {
            $query->latest('id');
        } else {
            $query->where('is_published', true)->latest('published_at')->latest('id');
        }

        return view('announcements.index', ['announcements' => $query->paginate(10)]);
    }

    public function create(): View
    {
        return view('announcements.form', [
            'announcement' => new Announcement(),
            'telegramPreview' => null,
            'telegramTarget' => null,
            'telegramTargetAvailable' => false,
        ]);
    }

    public function store(SaveAnnouncementRequest $request): RedirectResponse
    {
        $announcement = DB::transaction(function () use ($request): Announcement {
            $announcement = Announcement::create([
                ...$request->safe()->only(['title', 'body']),
                'is_published' => false,
            ]);
            $this->recordOperation($request->user(), $announcement, 'created');

            return $announcement;
        }, 5);

        return redirect()->route('announcements.edit', $announcement)->with('status', '公告已保存为草稿。');
    }

    public function edit(Announcement $announcement, TelegramAnnouncementService $telegram): View
    {
        return view('announcements.form', [
            'announcement' => $announcement,
            'telegramPreview' => $telegram->preview($announcement),
            'telegramTarget' => $telegram->selectedTarget(),
            'telegramTargetAvailable' => $telegram->targetAvailable(),
        ]);
    }

    public function update(SaveAnnouncementRequest $request, Announcement $announcement): RedirectResponse
    {
        DB::transaction(function () use ($request, $announcement): void {
            DB::table('announcements')->where('id', $announcement->id)->update(['id' => DB::raw('id')]);
            $announcement->refresh();
            $before = $announcement->only(['title', 'body', 'is_published', 'published_at']);
            $announcement->fill($request->safe()->only(['title', 'body']));

            if ($announcement->isDirty()) {
                $announcement->save();
                $this->recordOperation($request->user(), $announcement, 'updated', $before);
            }
        }, 5);

        return redirect()->route('announcements.edit', $announcement)->with('status', '公告已保存。');
    }

    public function updatePublication(UpdateAnnouncementPublicationRequest $request, Announcement $announcement, TelegramAnnouncementService $telegram): RedirectResponse
    {
        $isPublished = $request->boolean('is_published');
        $pushMembers = $request->boolean('push_members');
        $pushTarget = $request->boolean('push_target');

        if ($isPublished && $pushTarget && ! $telegram->targetAvailable()) {
            return back()->withInput()->withErrors(['push_target' => '当前没有可用的公告目标，请先在 Telegram 设置中核验并选择。']);
        }

        $push = ['members' => 0, 'target' => 0];
        DB::transaction(function () use ($request, $announcement, $telegram, $isPublished, $pushMembers, $pushTarget, &$push): void {
            DB::table('announcements')->where('id', $announcement->id)->update(['id' => DB::raw('id')]);
            $announcement->refresh();

            if ($announcement->is_published === $isPublished) {
                return;
            }

            $before = $announcement->only(['title', 'body', 'is_published', 'published_at']);
            $announcement->is_published = $isPublished;

            if ($isPublished) {
                $announcement->published_at = now();
            }

            $announcement->save();
            $operation = $this->recordOperation($request->user(), $announcement, $isPublished ? 'published' : 'unpublished', $before);

            if ($isPublished) {
                $push = $telegram->createDeliveries($announcement, $operation, $pushMembers, $pushTarget);
            } else {
                $telegram->cancelPending($announcement, 'announcement_withdrawn');
            }
        }, 5);

        $message = $announcement->is_published ? '公告已发布，成员现在可以阅读。' : '公告已撤回，成员不再可见。';
        $queued = $push['members'] + $push['target'];
        if ($queued > 0) {
            $message .= ' 已生成 '.$queued.' 条 Telegram 推送。';
        } elseif ($isPublished && ($pushMembers || $pushTarget)) {
            $message .= ' 当前没有可发送的订阅成员或可用目标，未生成推送。';
        }

        return redirect()->route('announcements.edit', $announcement)->with('status', $message);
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
