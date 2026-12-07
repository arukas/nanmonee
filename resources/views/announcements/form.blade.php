@extends('layouts.app')
@section('title', $announcement->exists ? '编辑公告' : '新建公告')
@section('description', '保存纯文本内容，单独控制发布与撤回。')

@section('header-action')
    <a class="button button-secondary" href="{{ route('announcements.index') }}">返回公告列表</a>
@endsection

@section('content')
    <div class="content-grid">
        <section class="panel form-panel">
            <h2>公告内容</h2>
            <form class="form-stack" method="post" action="{{ $announcement->exists ? route('announcements.update', $announcement) : route('announcements.store') }}">
                @csrf
                @if ($announcement->exists) @method('put') @endif
                <x-field name="title" label="公告标题" :value="$announcement->title" maxlength="120" placeholder="例如：使用提醒" required />
                @php($bodyValue = old('body', $announcement->body))
                <div class="field">
                    <label for="body">公告正文</label>
                    <textarea id="body" name="body" rows="10" maxlength="10000" required aria-invalid="{{ $errors->has('body') ? 'true' : 'false' }}" aria-describedby="body-help" placeholder="填写需要告知成员的内容">{{ is_scalar($bodyValue) ? $bodyValue : '' }}</textarea>
                    <p id="body-help" @class(['field-hint', 'field-error' => $errors->has('body')])>{{ $errors->first('body') ?: '最多 10000 个字符，保留换行；内容按纯文本显示。' }}</p>
                </div>
                <div class="form-actions"><button class="button button-primary" type="submit">{{ $announcement->exists ? '保存公告' : '保存为草稿' }}</button></div>
            </form>
        </section>
        <aside class="panel guide-panel">
            <div class="section-heading">
                <h2>发布状态</h2>
                <span @class(['badge', 'badge-active' => $announcement->is_published, 'badge-inactive' => ! $announcement->is_published])>{{ $announcement->is_published ? '已发布' : '未发布' }}</span>
            </div>
            @if ($announcement->exists)
                <form class="form-stack" method="post" action="{{ route('announcements.publication', $announcement) }}">
                    @csrf
                    @method('patch')
                    <input type="hidden" name="is_published" value="{{ $announcement->is_published ? '0' : '1' }}">
                    @if (! $announcement->is_published)
                        <fieldset class="field">
                            <legend>发布时推送</legend>
                            <label class="checkbox-label">
                                <input type="checkbox" name="push_members" value="1" @checked(old('push_members'))>
                                推送给已订阅成员的 Telegram 私聊
                            </label>
                            <label class="checkbox-label">
                                <input type="checkbox" name="push_target" value="1" @checked(old('push_target')) @disabled(! $telegramTargetAvailable)>
                                @if ($telegramTarget)
                                    推送到 {{ $telegramTarget->displayName() }}（{{ $telegramTarget->typeLabel() }}）
                                @else
                                    推送到选定群组/频道
                                @endif
                            </label>
                            @if (! $telegramTargetAvailable)
                                <p class="field-hint">当前没有可用公告目标；请先在 Telegram 设置中核验并选择。</p>
                            @endif
                            <p class="field-hint">默认不勾选。群组/频道的全部成员可能看到内容，公开目标也可能对站外可见。</p>
                        </fieldset>
                        <div class="field">
                            <label for="telegram-preview">Telegram 发送预览（纯文本，最多 1000 字）</label>
                            <textarea id="telegram-preview" rows="8" readonly>{{ $telegramPreview }}</textarea>
                        </div>
                    @else
                        <p class="muted">公告已发布。修改内容不会追加推送；撤回后重新发布时可按新的选项生成推送。</p>
                    @endif
                    <p class="muted">{{ $announcement->is_published ? '成员可以阅读当前公告。保存内容后立即生效，也可以先撤回再修改。' : '成员无法看到当前公告。确认保存的内容后，再发布给成员。' }}</p>
                    <div class="form-actions"><button @class(['button', 'button-danger' => $announcement->is_published, 'button-primary' => ! $announcement->is_published]) type="submit">{{ $announcement->is_published ? '撤回公告' : '发布公告' }}</button></div>
                </form>
            @else
                <p class="page-note">新公告先保存为草稿，检查内容后再发布。</p>
            @endif
            <ol class="guide-steps">
                <li><strong>纯文本公告</strong><span class="muted">适合发布使用说明与站点通知，文字和换行会保留。</span></li>
                <li><strong>随时撤回</strong><span class="muted">撤回后成员不再可见，内容与操作记录仍保留，可再次发布。</span></li>
            </ol>
        </aside>
    </div>
@endsection
