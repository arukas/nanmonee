@extends('layouts.app')
@section('title', 'Telegram Bot')
@section('description', '接入站点 Bot、核验身份、管理 Webhook 与消息投递。')

@section('content')
    @php
        $statusLabels = [
            'pending' => '待发送', 'sending' => '发送中', 'sent' => '已发送',
            'failed' => '发送失败', 'unknown' => '结果未知', 'cancelled' => '已取消',
        ];
        $kindLabels = ['reply' => '命令回复', 'daily' => '日报', 'announcement' => '公告推送', 'quota_alert' => '流量预警', 'expiry_reminder' => '到期提醒', 'test' => '测试通知'];
    @endphp

    <div class="content-grid">
        <section class="panel form-panel">
            <div class="section-heading">
                <h2>接入状态</h2>
                <span @class(['badge', 'badge-active' => $settings->is_enabled, 'badge-inactive' => ! $settings->is_enabled])>{{ $settings->is_enabled ? '站点已启用' : '站点未启用' }}</span>
            </div>
            <dl class="detail-list">
                <div><dt>环境总开关</dt><dd>{{ $environment['enabled'] ? '开启（true）' : '关闭或非法值' }}</dd></div>
                <div><dt>环境 Token</dt><dd>{{ $environment['has_token'] ? '已提供，可导入' : '未提供' }}</dd></div>
                <div><dt>初始公告目标</dt><dd>{{ $environment['group_id'] ?? '未配置' }}</dd></div>
                <div><dt>已保存 Bot</dt><dd>{{ $settings->bot_username ? '@'.$settings->bot_username : '尚未导入' }}@if ($settings->bot_id)<br><span class="muted">ID {{ $settings->bot_id }}</span>@endif</dd></div>
                <div><dt>身份核验</dt><dd>{{ $settings->verified_at?->toDateTimeString() ?? '未核验' }}</dd></div>
                <div><dt>Webhook</dt><dd class="tabular">{{ $settings->webhook_url ?: '未注册' }}<br><span class="muted">{{ $settings->webhook_secret ? '已设置来源密钥' : '未设置来源密钥' }}</span></dd></div>
                <div><dt>待发送消息</dt><dd>{{ $pendingDeliveries }} 条</dd></div>
                <div><dt>最近错误码</dt><dd>{{ $settings->last_error_code ?: '无' }}</dd></div>
                <div><dt>配置版本</dt><dd>{{ $settings->version }}</dd></div>
            </dl>
            <div class="form-actions">
                <form method="post" action="{{ route('settings.telegram.import') }}">
                    @csrf
                    <button class="button button-primary" type="submit">从环境导入 / 重新核验</button>
                </form>
                <form method="post" action="{{ route('settings.telegram.diagnostics') }}">
                    @csrf
                    <button class="button button-secondary" type="submit">只读诊断</button>
                </form>
            </div>
            <form method="post" action="{{ route('settings.telegram.schedule.update') }}" class="inline-form">
                @csrf
                @method('patch')
                <div class="field">
                    <label for="daily_report_time">日报发送时间</label>
                    <input id="daily_report_time" name="daily_report_time" type="time" value="{{ substr($settings->daily_report_time, 0, 5) }}" required>
                    <p class="field-hint">站点时区 {{ $businessTimezone }}。每天到这个时间只补最近一期日报，不批量补发历史。</p>
                </div>
                <button class="button button-secondary" type="submit">保存日报时间</button>
            </form>
            @if ($diagnostics)
                <div class="notice" role="status">
                    <strong>诊断结果</strong><br>
                    Bot 身份：{{ $diagnostics['bot_ok'] ? '正常' : '失败' }}{{ $diagnostics['bot_username'] ? '（@'.$diagnostics['bot_username'].'）' : '' }}<br>
                    Webhook：{{ $diagnostics['webhook_ok'] ? '可读取' : '读取失败' }}，待处理更新 {{ $diagnostics['pending_updates'] }} 条{{ $diagnostics['has_webhook_error'] ? '，Telegram 记录了最近一次回调错误' : '' }}
                </div>
            @endif
        </section>

        <aside class="panel guide-panel">
            <p class="eyebrow">安全边界</p>
            <h2>环境开关优先</h2>
            <ol class="guide-steps">
                <li><strong>总开关</strong><span class="muted">只有 TELEGRAM_SERVICE_ENABLE 为明确的 true 时才允许生成与发送消息；非法值按关闭处理。</span></li>
                <li><strong>面板保存为准</strong><span class="muted">Token 导入后加密保存，后续不再被环境变量覆盖；需要换 Token 时在这里明确重新导入。</span></li>
                <li><strong>不在打开页面时外呼</strong><span class="muted">注册 Webhook、诊断和导入都由按钮明确触发，打开页面不会发送测试消息。</span></li>
                <li><strong>秘密不回显</strong><span class="muted">Token 与 Webhook 来源密钥只显示是否已配置，不显示内容，也不写入操作记录。</span></li>
            </ol>
        </aside>
    </div>

    <section class="panel" aria-label="公告目标">
        <div class="section-heading">
            <h2>公告目标</h2>
            <span class="muted">发现不等于启用；只有管理员选择后才会推送</span>
        </div>

        @if ($selectedChat)
            <dl class="detail-list">
                <div><dt>当前目标</dt><dd><strong>{{ $selectedChat->displayName() }}</strong></dd></div>
                <div><dt>类型</dt><dd>{{ $selectedChat->typeLabel() }}</dd></div>
                <div><dt>Chat ID</dt><dd class="tabular">{{ $selectedChat->chat_id }}</dd></div>
                <div><dt>公开用户名</dt><dd>{{ $selectedChat->username ? '@'.$selectedChat->username : '无（私密目标）' }}</dd></div>
                <div><dt>Bot 状态</dt><dd>{{ $selectedChat->botStatusLabel() }}@if ($selectedChat->type === \App\Models\TelegramChat::TYPE_CHANNEL)<span class="muted"> · {{ $selectedChat->can_post_messages ? '可发布消息' : '未授予发布消息' }}</span>@endif</dd></div>
                <div><dt>最近核验</dt><dd class="tabular">{{ $selectedChat->last_checked_at?->toDateTimeString() ?? '尚未核验，请刷新权限' }}</dd></div>
            </dl>
            @if (! $selectedChat->isUsable())
                <div class="feedback feedback-error" role="alert">当前目标暂不可用：{{ $selectedChat->last_error_code ?: '需要管理员权限' }}。请修复 Telegram 权限后刷新；恢复后需重新选择。</div>
            @endif
            <div class="form-actions">
                <form method="post" action="{{ route('settings.telegram.chats.refresh', $selectedChat) }}">
                    @csrf
                    <button class="button button-secondary" type="submit">刷新当前目标权限</button>
                </form>
                <form method="post" action="{{ route('settings.telegram.target.clear') }}">
                    @csrf
                    @method('delete')
                    <button class="button button-secondary" type="submit">取消公告目标</button>
                </form>
            </div>
        @else
            <p class="page-note">尚未选择公告目标。自动发现或手动补录只会加入候选，必须在这里明确选择才会启用推送。</p>
        @endif

        @error('telegram_target')
            <div class="feedback feedback-error" role="alert">{{ $message }}</div>
        @enderror

        <h3>候选群组 / 频道</h3>
        @if ($chats->isEmpty())
            <p class="page-note">还没有候选。把 Bot 加入群组或频道并设为管理员，或手动填写 chat ID / @username。</p>
        @else
            <div class="table-scroll" role="region" aria-label="候选群组与频道表格" tabindex="0">
                <table>
                    <thead><tr><th scope="col">名称</th><th scope="col">类型</th><th scope="col">Chat ID</th><th scope="col">状态</th><th scope="col">操作</th></tr></thead>
                    <tbody>
                    @foreach ($chats as $chat)
                        <tr>
                            <td>
                                <span class="table-name">{{ $chat->displayName() }}</span>
                                @if ($chat->username)<span class="table-username muted">{{ '@'.$chat->username }}</span>@endif
                                @if ($chat->isSelected($settings))<span class="badge badge-active">当前目标</span>@endif
                                @if ($chat->migrated_to_chat_id)<span class="table-username muted">已升级为 {{ $chat->migrated_to_chat_id }}，请手动补录新 ID</span>@endif
                            </td>
                            <td>{{ $chat->typeLabel() }}</td>
                            <td class="tabular">{{ $chat->chat_id }}</td>
                            <td>
                                {{ $chat->botStatusLabel() }}
                                @if ($chat->type === \App\Models\TelegramChat::TYPE_CHANNEL)
                                    <span class="muted">· {{ $chat->can_post_messages ? '可发布' : '不可发布' }}</span>
                                @endif
                                <span class="table-username muted">核验 {{ $chat->last_checked_at?->toDateTimeString() ?? '未核验' }}</span>
                            </td>
                            <td>
                                <div class="table-actions">
                                    <form method="post" action="{{ route('settings.telegram.chats.refresh', $chat) }}">
                                        @csrf
                                        <button class="button button-secondary" type="submit">刷新</button>
                                    </form>
                                    @if ($chat->isUsable() && ! $chat->isSelected($settings))
                                        <form method="post" action="{{ route('settings.telegram.chats.select', $chat) }}">
                                            @csrf
                                            @method('put')
                                            <button class="button button-primary" type="submit">选择为目标</button>
                                        </form>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        <h3>手动补录</h3>
        <form class="form-stack" method="post" action="{{ route('settings.telegram.chats.store') }}">
            @csrf
            <div class="field">
                <label for="chat-query">chat ID 或 @username</label>
                <input id="chat-query" name="query" type="text" required maxlength="100" autocomplete="off" spellcheck="false" aria-invalid="{{ $errors->has('query') ? 'true' : 'false' }}" aria-describedby="chat-query-help" placeholder="-1001234567890 或 @channel_name">
                <p id="chat-query-help" @class(['field-hint', 'field-error' => $errors->has('query')])>{{ $errors->first('query') ?: '私有群/私有频道请填写数字 chat ID；显示名和邀请链接不是 chat ID。加入候选后仍需选择才会启用。' }}</p>
            </div>
            <div class="form-actions"><button class="button button-primary" type="submit">核验并加入候选</button></div>
        </form>
    </section>

    <div class="content-grid">
        <section class="panel form-panel">
            <h2>更换 Bot Token</h2>
            <form class="form-stack" method="post" action="{{ route('settings.telegram.token.update') }}">
                @csrf
                @method('put')
                <div class="field">
                    <label for="token">新的 Bot Token</label>
                    <input id="token" name="token" type="password" required autocomplete="off" spellcheck="false" aria-invalid="{{ $errors->has('token') ? 'true' : 'false' }}" aria-describedby="token-help" placeholder="123456789:AA…">
                    <p id="token-help" @class(['field-hint', 'field-error' => $errors->has('token')])>{{ $errors->first('token') ?: '先向 Telegram 核验身份，成功后才保存；换成不同 Bot 时会停用旧绑定、旧目标并取消未发送消息。' }}</p>
                </div>
                <div class="form-actions"><button class="button button-primary" type="submit">核验并保存</button></div>
            </form>
        </section>

        <section class="panel form-panel">
            <h2>运行控制</h2>
            <form class="form-stack" method="post" action="{{ route('settings.telegram.status') }}">
                @csrf
                @method('patch')
                <input type="hidden" name="enabled" value="{{ $settings->is_enabled ? '0' : '1' }}">
                <p class="muted">{{ $settings->is_enabled ? '停用后不再生成或发送消息，排队任务会在发送前取消。' : '启用后才会处理命令回复、日报与公告推送；仍需环境总开关开启。' }}</p>
                <div class="form-actions"><button @class(['button', 'button-danger' => $settings->is_enabled, 'button-primary' => ! $settings->is_enabled]) type="submit">{{ $settings->is_enabled ? '停用站点 Bot' : '启用站点 Bot' }}</button></div>
            </form>
            <div class="form-actions">
                <form method="post" action="{{ route('settings.telegram.webhook.update') }}">
                    @csrf
                    @method('put')
                    <button class="button button-secondary" type="submit" @disabled(! $settings->isVerified())>注册 / 刷新 Webhook</button>
                </form>
                @if ($settings->webhook_url)
                    <form method="post" action="{{ route('settings.telegram.webhook.delete') }}">
                        @csrf
                        @method('delete')
                        <button class="button button-danger" type="submit">删除 Webhook</button>
                    </form>
                @endif
            </div>
            <p class="field-hint">同一 Bot 同时只能有一个 Webhook；切换环境前先确认旧地址不再接收更新。</p>
        </section>
    </div>

    <section class="panel" aria-label="最近的 Telegram 投递">
        <div class="section-heading">
            <h2>最近投递</h2>
            <span class="muted">不保存聊天原文，只保留安全错误码</span>
        </div>
        @if ($recentDeliveries->isEmpty())
            <p class="page-note">还没有投递记录。注册 Webhook 后，在私聊中发送 /help 可验证基础收发。</p>
        @else
            <div class="table-scroll" role="region" aria-label="最近的 Telegram 投递表格" tabindex="0">
                <table>
                    <thead><tr><th scope="col">类型</th><th scope="col">目标</th><th scope="col">状态</th><th scope="col">尝试</th><th scope="col">时间</th><th scope="col">错误码</th></tr></thead>
                    <tbody>
                    @foreach ($recentDeliveries as $delivery)
                        <tr>
                            <td>{{ $kindLabels[$delivery->kind] ?? $delivery->kind }}</td>
                            <td class="tabular">{{ $delivery->chat_id }}</td>
                            <td>{{ $statusLabels[$delivery->status] ?? $delivery->status }}</td>
                            <td>{{ $delivery->attempts }}</td>
                            <td class="tabular">{{ $delivery->created_at?->toDateTimeString() }}</td>
                            <td>{{ $delivery->error_code ?: '—' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection
