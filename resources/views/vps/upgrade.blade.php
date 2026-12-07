@php
    $release = $vps->nodeRelease;
    $state = $vps->upgradeState();
    $labels = ['idle' => '未安排', 'pending' => '等待执行', 'succeeded' => '已完成', 'failed' => '失败'];
    $badges = ['idle' => 'badge-inactive', 'pending' => 'badge-active', 'succeeded' => 'badge-active', 'failed' => 'badge-inactive'];
    // Every node on the host shares one binary, so the version they report is the
    // single source of truth for "what is running".
    $versions = $vps->nodes->pluck('systemStatus.agent_version')->filter()->unique()->sort()->values();
    $releases = \App\Models\NodeRelease::query()->where('is_active', true)->orderByDesc('version')->get();
@endphp

<section class="panel space-y-4" id="upgrade" aria-labelledby="upgrade-heading">
    <div class="section-heading">
        <h2 id="upgrade-heading">Agent 版本与升级</h2>
        <span @class(['badge', $badges[$state]])>{{ $labels[$state] }}</span>
    </div>

    <dl class="detail-list">
        <div><dt>运行版本</dt><dd class="tabular">{{ $versions->isEmpty() ? '—' : $versions->implode(' / ') }}</dd></div>
        <div><dt>目标版本</dt><dd class="tabular">{{ $release?->version ?? '未指定' }}</dd></div>
        <div><dt>升级请求</dt><dd class="tabular">{{ $vps->upgrade_request_id ?? '—' }}</dd></div>
        <div><dt>请求时间（UTC）</dt><dd class="tabular">{{ $vps->upgrade_requested_at?->format('Y-m-d H:i:s') ?? '—' }}</dd></div>
        <div><dt>完成时间（UTC）</dt><dd class="tabular">{{ $vps->upgrade_completed_at?->format('Y-m-d H:i:s') ?? '—' }}</dd></div>
        <div><dt>升级器</dt><dd class="tabular">{{ $vps->updater_version ?? '未运行' }}<span class="muted block">最后通信：{{ $vps->updater_last_seen_at?->format('Y-m-d H:i:s') ?? '从未' }}</span></dd></div>
    </dl>

    @if ($vps->upgrade_error)
        <p class="feedback feedback-error">上次升级失败：{{ $vps->upgrade_error }}</p>
    @endif

    @if ($versions->isNotEmpty() && $release !== null && ! $versions->contains($release->version))
        <p class="page-note">运行版本与目标版本不一致：VPS 上的定时器会在下一个周期执行升级并回传结果。</p>
    @endif

    <form class="form-stack" method="post" action="{{ route('vps.upgrade.request', $vps) }}">
        @csrf
        <label class="field">
            <span>升级到</span>
            <select name="node_release_id" required>
                @foreach ($releases as $option)
                    <option value="{{ $option->id }}" @selected($release?->id === $option->id)>{{ $option->version }}@if ($option->notes) · {{ $option->notes }}@endif</option>
                @endforeach
            </select>
        </label>
        @if ($releases->isEmpty())
            <p class="field-hint">还没有可用版本，请先在<a href="{{ route('releases.index') }}">版本登记</a>登记发布包。</p>
        @elseif (! $vps->is_active)
            <p class="field-hint">该 VPS 已停用，请先启用后再提交升级请求。</p>
        @endif
        <div class="form-actions">
            <button class="button button-primary" type="submit" @disabled($releases->isEmpty() || ! $vps->is_active)>提交升级请求</button>
        </div>
        <p class="field-hint">面板只登记目标版本；VPS 上的 root 定时器（nanmonee-node-updater.timer）下载、校验并切换 binary，失败会回滚到原版本。agent 本身不具备提权能力。</p>
    </form>

    @if ($vps->upgrade_request_id !== null && $vps->upgrade_outcome === null)
        <form method="post" action="{{ route('vps.upgrade.cancel', $vps) }}">
            @csrf
            <input type="hidden" name="upgrade_request_id" value="{{ $vps->upgrade_request_id }}">
            <button class="button button-secondary" type="submit">撤销未执行的请求</button>
        </form>
    @endif

    <form method="post" action="{{ route('vps.updater.install', $vps) }}">
        @csrf
        <button class="button button-secondary" type="submit">下载升级器安装脚本</button>
    </form>
    <p class="page-note">安装脚本会写入 <code>/etc/nanmonee-node/updater.json</code>（0400）并启用定时器；重新下载会轮换令牌，旧令牌立即失效。</p>
</section>
