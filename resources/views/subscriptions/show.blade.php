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
    <section class="panel" aria-label="订阅状态">
        <div class="section-heading">
            <h2>订阅状态</h2>
            <span @class(['badge', 'badge-active' => $links !== [], 'badge-inactive' => $links === []])>{{ $status }}</span>
        </div>
        <p class="usage-description muted">{{ $description }}</p>
        <details class="inline-details">
            <summary>停权与恢复说明</summary>
            <p class="field-hint">恢复权益后可继续使用原有效链接。下载被拒绝不代表已导入配置自动消失；节点停权等待成功同步，通信故障会延迟生效。</p>
        </details>
    </section>

    @if ($credential)
        @include('subscriptions.settings')
    @endif

    @if ($available)
        <div class="content-grid content-grid-equal subscription-section subscription-formats">
            @foreach ($formats as $format)
                @continue(! $credential->allowsFormat($format->value))
                @php($key = $format->value)
                @php($label = $format->label())
                <section id="{{ $key }}" @class(['panel', 'subscription-format', 'subscription-quantumult' => $key === 'qx']) aria-label="{{ $label }} 订阅">
                    <div class="section-heading"><h2>{{ $label }}</h2><span class="muted">{{ $format->versionLabel() }} · {{ strtoupper($format->extension()) }}</span></div>
                    @if (isset($links[$key]))
                        <div @class(['content-grid' => $key === 'qx'])>
                            @include('subscriptions.link', ['url' => $links[$key], 'caption' => $key === 'qx' ? '完整配置链接' : $label.' 订阅链接', 'downloadConfig' => true])
                            @if ($key === 'qx')
                                @include('subscriptions.link', ['key' => 'qx-nodes', 'label' => $label.' 节点资源', 'url' => $qxNodesLink, 'caption' => '节点资源链接', 'downloadConfig' => false])
                            @endif
                        </div>
                    @else
                        <p class="muted">当前授权节点中没有 Quantumult X 支持的协议。可用协议为 VLESS Reality/Vision、AnyTLS 和 Hysteria2。</p>
                    @endif
                    <div class="form-actions usage-description subscription-card-links">
                        <a class="table-action" href="{{ route('help') }}#{{ $key }}">{{ $label }} 导入步骤</a>
                        @if ($format->supportsTemplate())
                            <a class="table-action" href="{{ route('subscription.templates.edit', $key) }}">编辑模板</a>
                        @endif
                    </div>
                </section>
            @endforeach
            @foreach (['mihomo-age', 'sub-store'] as $key)
                @if (isset($links[$key]))
                    @php($label = $credential::FORMAT_LABELS[$key])
                    <section id="{{ $key }}" class="panel subscription-format" aria-label="{{ $label }} 订阅">
                        <div class="section-heading"><h2>{{ $label }}</h2></div>
                        @include('subscriptions.link', ['url' => $links[$key], 'caption' => $label.' 订阅链接', 'downloadConfig' => true])
                        @if ($key === 'mihomo-age')
                            <p class="field-hint">将私钥填入客户端此订阅的「Age 私钥」。</p>
                        @elseif ($credential->substore_encrypted)
                            <p class="field-hint">在自己的 Sub-Store 中新建远程订阅，将 <code>#age-secret-key=你的私钥</code> 追加到来源链接末尾。该实例会读取私钥。</p>
                        @endif
                    </section>
                @endif
            @endforeach
        </div>
        <noscript><p class="page-note">可直接下载配置；启用 JavaScript 后可显示并复制订阅链接。</p></noscript>
    @endif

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
                                <th scope="row"><span class="table-name">{{ $node->name }}</span>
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
