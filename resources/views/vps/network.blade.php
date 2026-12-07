@php
    $snapshot = $vps->network_snapshot;
    $identity = $snapshot['asn']['data'] ?? null;
    $profile = $snapshot['profile']['data'] ?? null;
    $tier1 = $snapshot['tier1']['data'] ?? null;
    $networks = collect($tier1 ?? [])->map(fn ($network) => [
        ...$network,
        'label' => (config('vps-network.tier1')[$network['asn']] ?? '运营商').' · AS'.$network['asn'],
    ]);
    $latency = $snapshot['latency']['data'] ?? null;
    $measurement = $vps->network_measurement;
    $carriers = config('vps-network.carriers');
@endphp

<section class="panel space-y-4" id="network" aria-labelledby="network-heading">
    <div class="section-heading">
        <h2 id="network-heading">网络体检</h2>
        <form method="post" action="{{ route('vps.network.refresh', $vps) }}">
            @csrf
            <button type="submit" class="button button-secondary">更新公网数据</button>
        </form>
    </div>
    <p class="page-note">公网查询会把所测 IP 发送给 RIPEstat、IPQuery 和 Globalping。已查询的 VPS 每六小时更新；手动更新后可刷新页面查看。</p>

    @if ($snapshot === null)
        <p class="muted">还没有公网数据。可先更新公网数据，无需安装探针。</p>
    @elseif ($snapshot['ip'] === null)
        <p class="muted">未解析到可测量的公网 IP（{{ gmdate('Y-m-d H:i', $snapshot['checked_at']) }} UTC）。请检查登记地址和 DNS。</p>
    @else
        <p class="page-note">
            所测 IP <strong class="tabular">{{ $snapshot['ip'] }}</strong> · 最近查询 {{ gmdate('Y-m-d H:i', $snapshot['checked_at']) }} UTC
            @if ($snapshot['checked_at'] < now()->subHours(12)->timestamp) · 数据已超过 12 小时 @endif
        </p>
        <div class="content-grid">
            <div class="space-y-2">
                <h3>网络归属与风险</h3>
                <dl class="grid grid-cols-2 gap-3">
                    <div><dt class="muted text-sm">起源 ASN / 前缀</dt><dd class="tabular break-words">
                        @if ($identity)
                            {{ 'AS'.implode(' / AS', $identity['asns']) }} · {{ $identity['prefix'] }}
                        @else
                            未取得
                        @endif
                    </dd></div>
                    <div><dt class="muted text-sm">网络组织</dt><dd class="break-words">{{ $profile['organization'] ?? '未取得' }}</dd></div>
                    <div><dt class="muted text-sm">IPQuery 风险</dt><dd>
                        @if (isset($profile['score']))
                            {{ match ($profile['level']) {
                                'none' => '未命中', 'low' => '低', 'medium', 'moderate' => '中',
                                'high' => '高', 'critical' => '严重', default => $profile['level'] ?? '未提供等级',
                            } }} · {{ $profile['score'] }}/100
                            <span class="muted block">数据覆盖：{{ match ($profile['coverage']) {
                                'fresh' => '最新', 'stale' => '已过期', 'partial' => '部分', default => $profile['coverage'] ?? '未知',
                            } }}</span>
                        @else
                            未取得
                        @endif
                    </dd></div>
                    <div><dt class="muted text-sm">IP 分类</dt><dd>{{ empty($profile['flags']) ? ($profile ? '未命中这些分类' : '未取得') : implode('、', $profile['flags']) }}</dd></div>
                </dl>
                <p class="page-note">评分反映数据源已知的威胁与匿名网络信号；机房标记本身不表示滥用风险。</p>
            </div>
            <div class="space-y-2">
                <h3>Tier 1 · BGP 路径</h3>
                @if ($networks->isNotEmpty())
                    <p><span class="muted">观察到直邻：</span>{{ $networks->where('adjacent', true)->pluck('label')->join('、') ?: '未观测到' }}</p>
                    <details class="operation-changes">
                        <summary>查看 {{ $networks->count() }} 个 AS 路径样本</summary>
                        <ul class="space-y-2">
                            @foreach ($networks as $network)
                                <li>{{ $network['label'] }} · {{ $network['adjacent'] ? '直邻' : '路径中出现' }}
                                    <span class="muted block tabular break-words">{{ 'AS'.implode(' → AS', $network['path']) }}</span>
                                </li>
                            @endforeach
                        </ul>
                    </details>
                @else
                    <p class="muted">{{ $tier1 === null ? '未取得有效 BGP 路径。' : '本次 BGP 样本中没有匹配到已知 Tier 1。' }}</p>
                @endif
                <p class="page-note">RIPE RIS 样本以起源 ASN 为终点，可能只覆盖部分路径。直邻表示 AS 路径相邻，不能据此判断采购或对等关系。</p>
            </div>
        </div>
        @foreach (['asn' => 'RIPEstat ASN', 'profile' => 'IPQuery', 'tier1' => 'RIPE RIS 路径', 'latency' => 'Globalping'] as $key => $name)
            @if (! $snapshot[$key]['ok'])
                <p class="page-note">{{ $name }} 本次未取得数据。@if ($snapshot[$key]['at']) 显示 {{ gmdate('Y-m-d H:i', $snapshot[$key]['at']) }} UTC 的上次结果。 @endif</p>
            @endif
        @endforeach

        <h3>公开测试点 → VPS</h3>
        <p class="page-note">Globalping ICMP 平均 RTT，每个地点 3 包。探针随可用性变化。</p>
        @if ($latency !== null)
            <div class="table-scroll" tabindex="0" role="region" aria-label="公开测试点延迟表，可横向滚动">
                <table>
                    <thead><tr><th scope="col">测试点</th><th scope="col">平均 RTT / 丢包</th><th scope="col">探针网络</th></tr></thead>
                    <tbody>
                        @foreach (config('vps-network.points') as $country => $point)
                            @php
                                $result = $latency['points'][$country] ?? null;
                            @endphp
                            <tr>
                                <th scope="row">{{ $point['label'] }}@if (isset($result['city']))<span class="muted block">{{ $result['city'] }}</span>@endif</th>
                                <td class="tabular">
                                    {{ isset($result['rtt_ms']) ? number_format($result['rtt_ms'], 1).' ms' : match ($result['loss'] ?? null) {
                                        100, 100.0 => '无回应', default => $result === null ? '无可用探针' : '未取得',
                                    } }}
                                    @if (isset($result['loss']))<span class="muted block">{{ number_format($result['loss'], 0) }}% 丢包</span>@endif
                                </td>
                                <td>{{ $result['network'] ?? '—' }} @if (isset($result['asn'])) · AS{{ $result['asn'] }} @endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @else
            <p class="muted">还没有公开测试点结果。</p>
        @endif
    @endif

    <h3>VPS → 中国大陆三网</h3>
    <p class="page-note">从 VPS 实测 IPv4；ICMP 平均 RTT 只代表目标回包。跳点 ASN 来自 Team Cymru，线路标签只反映样本中回应的跳点。</p>
    @if ($measurement === null)
        <p class="muted">还没有三网实测报告。在该 VPS 安装探针后将自动显示。</p>
    @else
        <p class="page-note">
            VPS 出口 IPv4：{{ $measurement['egress_ip'] ?? '未取得' }} · 采样 {{ $vps->network_measured_at->format('Y-m-d H:i') }} UTC
            @if ($vps->network_measured_at->lt(now()->subHours(2))) · 数据已超过 2 小时 @endif
            @if (isset($snapshot['ip'], $measurement['egress_ip']) && $snapshot['ip'] !== $measurement['egress_ip'])
                · 出口与公网查询 IP 不同
            @endif
        </p>
        <div class="table-scroll" tabindex="0" role="region" aria-label="中国大陆三网实测表，可横向滚动">
            <table>
                <thead><tr><th scope="col">运营商 / 目标</th><th scope="col">观察到的线路</th><th scope="col">平均 RTT / 丢包</th><th scope="col">路由样本</th></tr></thead>
                <tbody>
                    @foreach ($carriers as $key => $carrier)
                        @php
                            $route = $measurement['carriers'][$key];
                            $hops = $route['hops'];
                            $seen = array_merge([], ...array_column($hops, 'asns'));
                            $lines = array_intersect_key($carrier['lines'], array_flip($seen));
                        @endphp
                        <tr>
                            <th scope="row">{{ $carrier['label'] }}<span class="muted block tabular">{{ $route['target'] }}</span></th>
                            <td>
                                @forelse ($lines as $asn => $name)
                                    <span class="block">{{ $name }} · AS{{ $asn }}</span>
                                @empty
                                    未识别线路
                                @endforelse
                            </td>
                            <td class="tabular">
                                {{ isset($route['rtt_ms']) ? number_format($route['rtt_ms'], 1).' ms' : (($route['loss'] ?? 0) == 100 ? '无回应' : '未取得') }}
                                @if (isset($route['loss']))<span class="muted block">{{ number_format($route['loss'], 0) }}% 丢包</span>@endif
                            </td>
                            <td>
                                @if ($hops !== [])
                                    <details class="operation-changes">
                                        <summary>{{ count($hops) }} 个公开跳点</summary>
                                        <ol class="tabular">
                                            @foreach ($hops as $hop)
                                                <li>{{ $hop['ttl'] }} · {{ $hop['ip'] }} @if ($hop['asns']) · {{ 'AS'.implode('/AS', $hop['asns']) }} @endif · {{ number_format($hop['rtt_ms'], 1) }} ms</li>
                                            @endforeach
                                        </ol>
                                    </details>
                                    <span class="muted">{{ in_array($route['target'], array_column($hops, 'ip'), true) ? '目标有路由回包' : '目标未回路由包' }}</span>
                                @else
                                    无公开跳点回应
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <details class="operation-changes">
        <summary>安装三网探针</summary>
        <p class="page-note">在使用 systemd 的 VPS 安装 Python 3、ping、traceroute 和 dig，上传脚本并执行下方命令。探针安装后立即测量，此后每小时运行。</p>
        <p class="tabular break-words"><code>sudo python3 vps-{{ $vps->id }}-network-probe.py --install</code></p>
        <p class="page-note">下载会撤销此前签发的探针凭证；下载后请重新安装。脚本含上报凭证，请妥善保管。</p>
        <form method="post" action="{{ route('vps.network.download', $vps) }}">
            @csrf
            <button type="submit" class="button button-secondary">生成并下载探针</button>
        </form>
    </details>
</section>
