@extends('layouts.app')
@section('title', '我的订阅')
@section('description', '获取自己的客户端配置，查看可用节点并管理订阅链接。')

@section('header-action')
    <div class="form-actions">
        <a class="button button-secondary" href="{{ route('subscription.templates.edit', 'mihomo') }}">订阅模板</a>
        <a class="button button-secondary" href="{{ route('help') }}">查看导入说明</a>
        <a class="button button-secondary" href="{{ route('usage') }}">查看用量与有效期</a>
    </div>
@endsection

@section('content')
    <section id="subscription-link" class="panel" aria-label="订阅状态">
        <div class="section-heading">
            <h2>{{ isset($links['auto']) ? '通用订阅链接' : '订阅状态' }}</h2>
            <span @class(['badge', 'badge-active' => $links !== [], 'badge-inactive' => $links === []])>{{ $status }}</span>
        </div>
        <p class="usage-description muted">{{ $description }}</p>
        @if ($links !== [] && count($domains) > 1)
            <nav class="form-actions subscription-domains" aria-label="订阅域名">
                <span class="field-hint">订阅域名</span>
                @foreach ($domains as $domain)
                    @if ($domain === $selectedDomain)
                        <span class="badge badge-active" aria-current="true">{{ $domain }}</span>
                    @else
                        <a class="table-action" href="{{ route('subscription.show', ['domain' => $domain]) }}#subscription-link">{{ $domain }}</a>
                    @endif
                @endforeach
            </nav>
        @endif
        @if (isset($links['auto']))
            @include('subscriptions.link', ['key' => 'auto', 'label' => '通用订阅', 'url' => $links['auto']])
            @if (isset($downloads['shadowrocket']))
                <p class="field-hint">小火箭请在「配置 → ＋」粘贴上方链接，下载后选「使用配置」。节点和规则一起更新。<a href="{{ route('subscription.templates.edit', 'shadowrocket') }}">编辑小火箭模板</a></p>
            @endif
            @if ($plainSubstore)
                <p class="field-hint">仅在自己信任的 Sub-Store 实例使用此链接。将来源的 User-Agent 设为 <code>Sub-Store</code> 可获取明文节点列表。此链接也能读取其他已开启的明文格式。</p>
            @endif
        @endif
        @if ($qxUnavailable)
            <p class="field-hint">当前授权节点中没有 Quantumult X 支持的协议。可用协议为 VLESS Reality/Vision、AnyTLS 和 Hysteria2。</p>
        @endif
        @if ($downloads !== [])
            <details class="inline-details">
                <summary>手动下载配置</summary>
                @if (isset($downloads['qx']))
                    <p class="field-hint">Quantumult X 用通用链接更新节点。如需完整配置，请下载 CONF 文件后导入。</p>
                @endif
                <div class="form-actions">
                    @foreach ($downloads as $format)
                        <a class="table-action" href="{{ route('subscription.download', $format->value) }}" rel="noreferrer" download>{{ $format->label() }} · {{ strtoupper($format->extension()) }}</a>
                    @endforeach
                </div>
            </details>
        @endif
        @foreach (['mihomo-age' => 'Clash age 加密', 'sub-store' => 'Sub-Store age 加密'] as $key => $label)
            @if (isset($links[$key]))
                <section id="{{ $key }}" class="subscription-encrypted" aria-label="{{ $label }} 订阅">
                    <h3>{{ $label }}</h3>
                    @include('subscriptions.link', ['url' => $links[$key]])
                    @if ($key === 'mihomo-age')
                        <p class="field-hint">将私钥填入客户端此订阅的「Age 私钥」。</p>
                    @else
                        <p class="field-hint">在自己的 Sub-Store 中新建远程订阅，将 <code>#age-secret-key=你的私钥</code> 追加到来源链接末尾。该实例会读取私钥。</p>
                    @endif
                </section>
            @endif
        @endforeach
        @if ($links !== [])
            <noscript><p class="page-note">启用 JavaScript 后可显示并复制链接。下载文件无需 JavaScript。</p></noscript>
        @endif
        @if ($credential)
            @include('subscriptions.settings')
        @endif
    </section>

    <section class="panel list-panel subscription-section" aria-label="我的可用节点">
        <div class="list-toolbar"><h2>可用节点 <span class="count">{{ $nodes->count() }}</span></h2><p class="muted">列表仅代表授权范围，通信状态不代表实际连接可用。</p></div>
        @if ($nodes->isEmpty())
            <div class="empty-state"><h3>暂无可下发节点</h3><p class="muted">请根据上方状态检查权益，或联系管理员。</p></div>
        @else
            <div class="table-scroll" tabindex="0" role="region" aria-label="可用节点列表，可横向滚动">
                <table class="table-cards">
                    <thead><tr><th scope="col">节点</th><th scope="col">类型</th><th scope="col">可用性</th><th scope="col">流量倍率</th><th scope="col">服务解锁</th></tr></thead>
                    <tbody>
                        @foreach ($nodes as $node)
                            @php($protocolIcon = $node->protocol->value.($node->protocol === \App\Enums\NodeProtocol::Vless ? '.png' : '.svg'))
                            @php($unlockSummary = \App\Services\VpsUnlock::memberSummary($node->vps))
                            @php($unlockTime = \App\Services\VpsUnlock::formatTime($unlockSummary['checked_at'], $businessTimezone))
                            <tr>
                                <th scope="row"><span class="table-name">{{ \App\Subscriptions\SubscriptionNodeName::format($node) }}</span>
                                    @if ($specs = $node->vps->networkSpecs())
                                        <span class="muted block">所属 VPS：{{ implode(' · ', $specs) }}</span>
                                    @endif
                                </th>
                                <td data-label="类型"><span class="protocol-type table-cell-value"><img class="protocol-logo" src="{{ asset('images/protocols/'.$protocolIcon) }}" alt="" aria-hidden="true" width="32" height="32" loading="lazy" decoding="async"><span>{{ $node->protocol->label() }}</span></span></td>
                                <td data-label="可用性"><x-node-communication :node="$node" /></td>
                                <td data-label="流量倍率" class="tabular"><span class="table-cell-value">{{ $node->traffic_multiplier }} 倍</span></td>
                                <td data-label="服务解锁">
                                    <div class="table-cell-value">
                                        @if ($unlockSummary['items'] !== [])
                                            <div class="unlock-chips">
                                                @foreach ($unlockSummary['items'] as $item)
                                                    <span class="unlock-chip unlock-chip-{{ $item['tone'] }}" title="{{ $item['label'] }}：{{ $item['text'] }}">{{ $item['label'] }} · {{ $item['short_text'] }}</span>
                                                @endforeach
                                            </div>
                                            @if ($unlockTime !== null)
                                                <span class="unlock-checked-at">最后检测：{{ $unlockTime }}（{{ $businessTimezone }}）</span>
                                            @endif
                                        @else
                                            <span class="muted">暂无检测记录</span>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    @if ($credential)
        <details class="panel advanced-operations subscription-section" @if ($errors->any()) open @endif>
            <summary class="advanced-summary">
                <span><strong>高级操作</strong><span class="muted">重置订阅及连接凭证</span></span>
                <x-icon name="chevron" class="advanced-chevron" />
            </summary>
            <div class="advanced-grid">
                @include('members.credential-reset-form', ['action' => route('subscription.reset')])
            </div>
        </details>
    @else
        <p class="page-note">访问凭证尚未准备，请联系管理员；本页不会自动创建凭证。</p>
    @endif
@endsection
