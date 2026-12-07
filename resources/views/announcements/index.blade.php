@extends('layouts.app')
@section('title', '站内公告')
@section('description', auth()->user()->is_admin ? '维护公告内容，发布后成员即可阅读。' : '查看站点通知与使用提醒。')

@section('header-action')
    @can('create', App\Models\Announcement::class)
        <a class="button button-primary" href="{{ route('announcements.create') }}">＋ 新建公告</a>
    @endcan
@endsection

@section('content')
    <section class="announcement-list" aria-label="公告列表">
        @forelse ($announcements as $announcement)
            <article class="panel announcement-card" aria-labelledby="announcement-{{ $announcement->id }}-title">
                <div class="section-heading">
                    <h2 id="announcement-{{ $announcement->id }}-title">{{ $announcement->title }}</h2>
                    @can('update', $announcement)
                        <span @class(['badge', 'badge-active' => $announcement->is_published, 'badge-inactive' => ! $announcement->is_published])>{{ $announcement->is_published ? '已发布' : '未发布' }}</span>
                    @endcan
                </div>
                <p class="muted announcement-date">
                    @if ($announcement->published_at)
                        {{ $announcement->is_published ? '发布于' : '上次发布' }} <time datetime="{{ $announcement->published_at->toIso8601String() }}">{{ $announcement->published_at->format('Y-m-d H:i') }} UTC</time>
                    @else
                        尚未发布
                    @endif
                </p>
                <div class="announcement-body">{{ $announcement->body }}</div>
                @can('update', $announcement)
                    <div class="form-actions">
                        <a class="table-action" href="{{ route('announcements.edit', $announcement) }}" aria-label="编辑 {{ $announcement->title }}">编辑公告 →</a>
                    </div>
                @endcan
            </article>
        @empty
            <div class="panel empty-state">
                <span class="empty-symbol" aria-hidden="true">◇</span>
                <h2>{{ auth()->user()->is_admin ? '还没有公告' : '暂无已发布公告' }}</h2>
                <p class="muted">{{ auth()->user()->is_admin ? '先保存一份草稿，确认内容后再发布给成员。' : '站点通知与使用提醒会显示在这里。' }}</p>
                @can('create', App\Models\Announcement::class)
                    <a class="button button-secondary" href="{{ route('announcements.create') }}">新建第一条公告</a>
                @endcan
            </div>
        @endforelse
    </section>
    @if ($announcements->hasPages())
        <nav class="pagination" aria-label="公告分页">
            <p class="muted">第 {{ $announcements->currentPage() }} / {{ $announcements->lastPage() }} 页 · 共 {{ $announcements->total() }} 条公告</p>
            <div>
                @if ($announcements->previousPageUrl())<a class="button button-secondary" href="{{ $announcements->previousPageUrl() }}">上一页</a>@endif
                @if ($announcements->nextPageUrl())<a class="button button-secondary" href="{{ $announcements->nextPageUrl() }}">下一页</a>@endif
            </div>
        </nav>
    @endif
@endsection
