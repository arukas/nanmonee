@php
    $isNodeDetail = $isNodeDetail ?? false;
    $unlockSnapshot = $vps->unlock_snapshot;
    $unlockCheckedAt = $vps->unlock_checked_at;
    $unlockRequestedAt = $vps->unlock_check_requested_at;
    $unlockServices = \App\Services\VpsUnlock::services();
    $unlockGroups = \App\Services\VpsUnlock::groups();
    $reportedServices = is_array($unlockSnapshot['services'] ?? null) ? $unlockSnapshot['services'] : [];
    $hasIpv6 = is_array($unlockSnapshot) && (
        ! empty($unlockSnapshot['egress_ipv6'])
        || collect($reportedServices)->contains(fn ($pair) => is_array($pair['ipv6'] ?? null))
    );
    $checkedAtLabel = \App\Services\VpsUnlock::formatTime($unlockCheckedAt, $businessTimezone);
    $requestedAtLabel = \App\Services\VpsUnlock::formatTime($unlockRequestedAt, $businessTimezone);
    $isStale = \App\Services\VpsUnlock::isStale($unlockCheckedAt);
@endphp

<section class="panel unlock-panel" id="unlock" aria-labelledby="unlock-heading">
    <div class="section-heading">
        <h2 id="unlock-heading">{{ $isNodeDetail ? '所属 VPS 服务解锁与地区判断' : '服务解锁与地区判断' }}</h2>
        @if ($isNodeDetail)
            <a class="button button-secondary" href="{{ route('vps.show', $vps) }}#unlock">前往 VPS 立即检测 →</a>
        @else
            <form method="post" action="{{ route('vps.unlock.refresh', $vps) }}">
                @csrf
                <button type="submit" class="button button-secondary" @disabled(! $hasUnlockCapableNode)>立即检测</button>
            </form>
        @endif
    </div>

    <p class="page-note">
        仅检测 VPS 本机直连出口（不含节点 WARP 分流）；每台 VPS 由单个在线代表节点每 6 小时自动探测一次，也可手动触发（5 分钟冷却）。
        @if (! $hasUnlockCapableNode)
            当前无支持解锁检测的在线节点（需 Agent 支持 <code>{{ \App\Services\VpsUnlock::PROTOCOL }}</code>）。
        @endif
    </p>

    @if ($vps->hasPendingUnlockCheck() && $requestedAtLabel !== null)
        <p class="page-note">等待节点执行手动检测（请求时间：{{ $requestedAtLabel }} · {{ $businessTimezone }}），通常在 1 分钟内回报。</p>
    @endif

    @if (! is_array($unlockSnapshot) || $unlockCheckedAt === null)
        <p class="muted">还没有服务解锁检测记录。待支持该能力的节点上线并完成首轮探测后自动显示。</p>
    @else
        <p class="page-note tabular">
            最后检测：<strong>{{ $checkedAtLabel }}</strong>（{{ $businessTimezone }}）
            @if ($isStale) · 数据已超过 12 小时 @endif
            @if (! empty($unlockSnapshot['egress_ipv4'])) · 出口 IPv4：<strong>{{ $unlockSnapshot['egress_ipv4'] }}</strong> @endif
            @if (! empty($unlockSnapshot['egress_ipv6'])) · 出口 IPv6：<strong>{{ $unlockSnapshot['egress_ipv6'] }}</strong> @endif
            @if (! empty($unlockReporterName)) · 上报节点：{{ $unlockReporterName }} @endif
            @if (! empty($unlockSnapshot['agent_version'])) · Agent {{ $unlockSnapshot['agent_version'] }} @endif
        </p>

        <div class="unlock-groups">
            @foreach ($unlockGroups as $groupKey => $groupLabel)
                <div class="unlock-group">
                    <h3>{{ $groupLabel }}</h3>
                    <div class="unlock-grid">
                        @foreach ($unlockServices as $serviceKey => $meta)
                            @if ($meta['group'] === $groupKey)
                                @php
                                    $pair = is_array($reportedServices[$serviceKey] ?? null) ? $reportedServices[$serviceKey] : [];
                                    $v4 = \App\Services\VpsUnlock::presentEntry(is_array($pair['ipv4'] ?? null) ? $pair['ipv4'] : null, $serviceKey);
                                    $v6 = $hasIpv6 ? \App\Services\VpsUnlock::presentEntry(is_array($pair['ipv6'] ?? null) ? $pair['ipv6'] : null, $serviceKey) : null;
                                @endphp
                                <article class="unlock-card">
                                    <div class="unlock-card-head">
                                        <strong class="unlock-card-title">{{ $meta['label'] }}</strong>
                                        @if (! $hasIpv6)
                                            <span
                                                @class(['badge', 'badge-'.$v4['tone'], 'unlock-badge-tip' => $v4['detail'] !== null])
                                                @if ($v4['detail'] !== null)
                                                    data-tooltip="{{ $v4['detail'] }}"
                                                    tabindex="0"
                                                    aria-label="{{ $v4['text'] }}：{{ $v4['detail'] }}"
                                                @endif
                                            >{{ $v4['text'] }}</span>
                                        @endif
                                    </div>
                                    @if ($hasIpv6)
                                        <div class="unlock-families">
                                            <div class="unlock-family-row">
                                                <span class="unlock-family-label">IPv4</span>
                                                <span
                                                    @class(['badge', 'badge-'.$v4['tone'], 'unlock-badge-tip' => $v4['detail'] !== null])
                                                    @if ($v4['detail'] !== null)
                                                        data-tooltip="{{ $v4['detail'] }}"
                                                        tabindex="0"
                                                        aria-label="{{ $v4['text'] }}：{{ $v4['detail'] }}"
                                                    @endif
                                                >{{ $v4['text'] }}</span>
                                            </div>
                                            <div class="unlock-family-row">
                                                <span class="unlock-family-label">IPv6</span>
                                                <span
                                                    @class(['badge', 'badge-'.$v6['tone'], 'unlock-badge-tip' => $v6['detail'] !== null])
                                                    @if ($v6['detail'] !== null)
                                                        data-tooltip="{{ $v6['detail'] }}"
                                                        tabindex="0"
                                                        aria-label="{{ $v6['text'] }}：{{ $v6['detail'] }}"
                                                    @endif
                                                >{{ $v6['text'] }}</span>
                                            </div>
                                        </div>
                                    @endif
                                </article>
                            @endif
                        @endforeach
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</section>
