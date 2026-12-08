@extends('layouts.app')
@section('title', 'Telegram 通知')
@section('description', '绑定本人 Telegram，接收流量预警、套餐到期提醒、每日用量和站内公告。')

@section('content')
    <div class="content-grid">
        <section class="form-panel">
            @unless ($botReady)
                <div class="notice" role="status">
                    站点尚未完成 Bot 接入或已停用，暂时不能绑定。管理员可在「Telegram Bot」设置页导入并启用后再试。
                </div>
            @endunless

            @if ($binding)
                <div class="panel">
                    <div class="section-heading">
                        <h2>已绑定</h2>
                        <span class="badge badge-active">Telegram {{ $binding->maskedTelegramId() }}</span>
                    </div>
                    <dl class="detail-list">
                        <div><dt>绑定时间</dt><dd>{{ $binding->created_at?->toDateTimeString() }}</dd></div>
                        <div><dt>每日用量</dt><dd>{{ $binding->daily_enabled ? '已开启' : '已关闭' }}</dd></div>
                        <div><dt>站内公告</dt><dd>{{ $binding->announcement_enabled ? '已开启' : '已关闭' }}</dd></div>
                        <div><dt>流量预警</dt><dd>{{ $binding->quota_alerts_enabled ? '已开启' : '已关闭' }}</dd></div>
                        <div><dt>套餐到期提醒</dt><dd>{{ $binding->expiry_reminders_enabled ? '已开启' : '已关闭' }}</dd></div>
                    </dl>

                    <form class="form-stack" method="post" action="{{ route('telegram.preferences') }}">
                        @csrf
                        @method('patch')
                        <fieldset class="field">
                            <legend>接收哪些私聊提醒</legend>
                            <input type="hidden" name="daily" value="0">
                            <label class="checkbox-label" for="daily">
                                <input id="daily" name="daily" type="checkbox" value="1" @checked($binding->daily_enabled)>
                                <span>每日用量与剩余额度</span>
                            </label>
                            <input type="hidden" name="announcement" value="0">
                            <label class="checkbox-label" for="announcement">
                                <input id="announcement" name="announcement" type="checkbox" value="1" @checked($binding->announcement_enabled)>
                                <span>站内公告发布时私聊提醒</span>
                            </label>
                            <input type="hidden" name="quota_alerts" value="0">
                            <label class="checkbox-label" for="quota-alerts">
                                <input id="quota-alerts" name="quota_alerts" type="checkbox" value="1" @checked($binding->quota_alerts_enabled)>
                                <span>流量预警（剩余低于 10% 或用尽时提醒）</span>
                            </label>
                            <input type="hidden" name="expiry_reminders" value="0">
                            <label class="checkbox-label" for="expiry-reminders">
                                <input id="expiry-reminders" name="expiry_reminders" type="checkbox" value="1" @checked($binding->expiry_reminders_enabled)>
                                <span>套餐到期提醒（到期前 3 天提醒）</span>
                            </label>
                            <p class="field-hint">关闭分类会立即取消该分类尚未发送的提醒；之后重新开启即可恢复。</p>
                        </fieldset>
                        <div class="form-actions">
                            <button class="button button-primary" type="submit">保存偏好</button>
                        </div>
                    </form>

                    <div class="form-actions">
                        @if ($botReady)
                            <form method="post" action="{{ route('telegram.test') }}">
                                @csrf
                                <button class="button button-secondary" type="submit">发送测试通知</button>
                            </form>
                        @endif
                        <form method="post" action="{{ route('telegram.unbind') }}">
                            @csrf
                            @method('delete')
                            <button class="button button-danger" type="submit">解绑并停止全部推送</button>
                        </form>
                    </div>
                    @if ($testDelivery)
                        @php
                            $testStatus = match ($testDelivery->status) {
                                'pending', 'sending' => '发送中',
                                'sent' => '已发送',
                                'failed' => $testDelivery->error_code === 'blocked' ? '发送失败，请确认 Bot 可以私聊你' : '发送失败，请稍后再试',
                                'unknown' => '送达状态待确认，请查看 Bot 私聊',
                                'cancelled' => '已取消',
                            };
                        @endphp
                        <p class="field-hint" role="status">最近的测试通知 <strong>{{ $testStatus }}</strong>
                            @if (in_array($testDelivery->status, ['pending', 'sending'], true))
                                <a href="{{ route('telegram.show') }}">刷新结果</a>
                            @endif
                        </p>
                    @endif
                    <p class="field-hint">解绑会删除绑定并取消所有待发提醒，之后可以重新绑定。</p>
                </div>
            @else
                <div class="panel">
                    <div class="section-heading">
                        <h2>尚未绑定</h2>
                        <span class="badge badge-inactive">未绑定</span>
                    </div>
                    <ol class="guide-steps">
                        <li><strong>生成绑定票据</strong><span class="muted">票据 {{ $ttlMinutes }} 分钟内有效，只显示一次。</span></li>
                        <li><strong>在 Telegram 中授权</strong><span class="muted">打开 Bot 私聊并发送票据命令；群聊中的命令不会被处理。</span></li>
                        <li><strong>回到本页确认</strong><span class="muted">只有登录的本人点击确认后才会完成绑定。</span></li>
                    </ol>
                </div>
            @endif

            @if ($ticket)
                <div class="panel">
                    <div class="section-heading">
                        <h2>{{ $ticket->isScanned() ? '确认绑定' : '等待 Telegram 授权' }}</h2>
                        <span class="badge {{ $ticket->isScanned() ? 'badge-active' : 'badge-inactive' }}">{{ $ticket->isScanned() ? '已收到授权' : '等待发送' }}</span>
                    </div>

                    @if ($ticket->isScanned())
                        <p>已收到 Telegram {{ $ticket->maskedTelegramId() }} 的授权。确认后，该 Telegram 将绑定到当前账号。</p>
                        @if ($binding)
                            <p class="field-hint">确认后会沿用当前通知偏好，并取消旧绑定的待发提醒。</p>
                        @endif
                        <div class="form-actions">
                            <form method="post" action="{{ route('telegram.confirm', $ticket) }}">
                                @csrf
                                <button class="button button-primary" type="submit">确认绑定</button>
                            </form>
                            <form method="post" action="{{ route('telegram.ticket.cancel') }}">
                                @csrf
                                @method('delete')
                                <button class="button button-secondary" type="submit">取消</button>
                            </form>
                        </div>
                    @else
                        <p>请在 {{ $ticket->expires_at->format('H:i') }} 前，用本人 Telegram 私聊 Bot 并发送下面的命令。发送后回到本页刷新。</p>
                        @if ($settings->bot_username)
                            <p>
                                <a class="button button-primary" href="https://t.me/{{ $settings->bot_username }}?start={{ rawurlencode($token) }}" target="_blank" rel="noopener noreferrer">打开 @{{ $settings->bot_username }}</a>
                            </p>
                        @endif
                        <p class="field-hint">如果按钮无法打开，请在 Bot 私聊中发送：</p>
                        <p><code>/start {{ $token }}</code></p>
                        <div class="form-actions">
                            <a class="button button-secondary" href="{{ route('telegram.show') }}">刷新状态</a>
                            <form method="post" action="{{ route('telegram.ticket.cancel') }}">
                                @csrf
                                @method('delete')
                                <button class="button button-quiet" type="submit">取消票据</button>
                            </form>
                        </div>
                    @endif
                </div>
            @elseif ($botReady)
                <div class="panel">
                    <div class="section-heading">
                        <h2>{{ $binding ? '更换绑定的 Telegram' : '生成绑定票据' }}</h2>
                    </div>
                    @if ($binding)
                        <p class="muted">新绑定会沿用当前通知偏好，旧绑定的待发提醒会被取消。</p>
                    @endif
                    <div class="form-actions">
                        <form method="post" action="{{ route('telegram.ticket') }}">
                            @csrf
                            <button class="button button-primary" type="submit">生成 {{ $ttlMinutes }} 分钟票据</button>
                        </form>
                    </div>
                </div>
            @endif
        </section>

        <aside class="panel guide-panel">
            <p class="eyebrow">隐私与安全</p>
            <h2>只绑定你本人</h2>
            <ol class="guide-steps">
                <li><strong>票据一次性</strong><span class="muted">票据只保存哈希，{{ $ttlMinutes }} 分钟后过期；成功绑定或取消后立即失效。</span></li>
                <li><strong>私聊确认</strong><span class="muted">Telegram 授权只记录到票据，必须由登录的本人回到网页确认。</span></li>
                <li><strong>一对一</strong><span class="muted">一个 Telegram 只能绑定一个账号；换绑会替换旧绑定并取消旧任务。</span></li>
                <li><strong>随时停止</strong><span class="muted">网页解绑或私聊发送 /stop 都会停止私人推送。</span></li>
            </ol>
        </aside>
    </div>
@endsection
