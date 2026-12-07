<?php

namespace App\Http\Controllers;

use App\Http\Requests\SaveAnnouncementRequest;
use App\Http\Requests\UpdateAnnouncementPublicationRequest;
use App\Models\Announcement;
use App\Services\AnnouncementManagement;
use App\Services\Telegram\TelegramAnnouncementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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

    public function store(SaveAnnouncementRequest $request, AnnouncementManagement $management): RedirectResponse
    {
        $announcement = $management->create($request->user(), $request->validated());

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

    public function update(SaveAnnouncementRequest $request, Announcement $announcement, AnnouncementManagement $management): RedirectResponse
    {
        $management->update($request->user(), $announcement, $request->validated());

        return redirect()->route('announcements.edit', $announcement)->with('status', '公告已保存。');
    }

    public function updatePublication(UpdateAnnouncementPublicationRequest $request, Announcement $announcement, AnnouncementManagement $management): RedirectResponse
    {
        $push = $management->setPublication($request->user(), $announcement, $request->validated())['deliveries'];

        $message = $announcement->is_published ? '公告已发布，成员现在可以阅读。' : '公告已撤回，成员不再可见。';
        $queued = $push['members'] + $push['target'];
        if ($queued > 0) {
            $message .= ' 已生成 '.$queued.' 条 Telegram 推送。';
        } elseif ($announcement->is_published && ($request->boolean('push_members') || $request->boolean('push_target'))) {
            $message .= ' 当前没有可发送的订阅成员或可用目标，未生成推送。';
        }

        return redirect()->route('announcements.edit', $announcement)->with('status', $message);
    }
}
