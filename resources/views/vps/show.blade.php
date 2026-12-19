@extends('layouts.app')
@section('title', $vps->name)
@section('description', '查看 VPS 信息与所属节点，并在此 VPS 下创建节点。')

@section('header-action')
    <div class="form-actions">
        <a class="button button-secondary" href="{{ route('vps.edit', $vps) }}">编辑 VPS</a>
        <a class="button button-secondary" href="{{ route('nodes.index', ['vps_id' => $vps->id, 'status' => 'all']) }}">筛选全部节点</a>
        @if ($vps->is_active)
            <a class="button button-primary" href="{{ route('vps.nodes.create', $vps) }}">＋ 新建节点</a>
        @endif
    </div>
@endsection

@section('content')
    <div class="content-grid">
        <section class="panel">
            <div class="section-heading"><h2>服务器信息</h2><a class="table-action" href="{{ route('vps.index') }}">返回列表</a></div>
            <dl class="detail-list">
                <div><dt>VPS 名称</dt><dd>{{ $vps->name }}</dd></div>
                <div><dt>状态</dt><dd><span @class(['badge', 'badge-active' => $vps->is_active, 'badge-inactive' => ! $vps->is_active])>{{ $vps->is_active ? '已启用' : '已停用' }}</span></dd></div>
                <div>
                    <dt>公网地址</dt>
                    <dd class="tabular">
                        {{ $vps->public_address }}
                        <span class="muted block">
                            @if ($vps->publicAddressFamily() === null)
                                域名地址 · 不自动改写
                            @elseif ($vps->auto_sync_public_address)
                                自动跟随 Agent 通信 IP
                            @else
                                已关闭自动跟随
                            @endif
                        </span>
                    </dd>
                </div>
                <div>
                    <dt>Agent 通信 IP</dt>
                    <dd class="tabular">
                        @if ($vps->observed_ip)
                            {{ $vps->observed_ip }}
                            @if ($vps->observed_ip_at)
                                <span class="muted block">最近观测（UTC）：<time datetime="{{ $vps->observed_ip_at->toIso8601String() }}">{{ $vps->observed_ip_at->format('Y-m-d H:i:s') }}</time></span>
                            @endif
                        @else
                            <span class="muted">尚未观测</span>
                        @endif
                    </dd>
                </div>
                <div><dt>线路与标称带宽</dt><dd>{{ implode(' · ', $vps->networkSpecs()) ?: '未配置' }}</dd></div>
                <div><dt>备注</dt><dd>{{ $vps->notes ?: '—' }}</dd></div>
                <div><dt>节点数</dt><dd>{{ $vps->nodes->count() }}（已启用 {{ $activeNodesCount }}）</dd></div>
                <div><dt>继承地址节点</dt><dd>{{ $inheritedCount }}</dd></div>
            </dl>
            @if ($vps->hasObservedIpMismatch())
                <div class="feedback feedback-warning space-y-2" role="status">
                    @if ($observedIpConflict)
                        <p>检测到 Agent 来自新公网 IP <strong class="tabular">{{ $vps->observed_ip }}</strong>，但该地址已被「{{ $observedIpConflict->name }}」占用，未自动更新。</p>
                    @elseif ($vps->canApplyObservedIp())
                        @if ($vps->auto_sync_public_address)
                            <p>检测到 Agent 来自新公网 IP <strong class="tabular">{{ $vps->observed_ip }}</strong>（当前登记为 <span class="tabular">{{ $vps->public_address }}</span>）。在线节点持续稳定满 {{ \App\Services\VpsAddressSync::CONFIRMATION_SECONDS }} 秒且无同机冲突时将自动同步，也可立即手动应用。</p>
                        @else
                            <p>检测到 Agent 来自新公网 IP <strong class="tabular">{{ $vps->observed_ip }}</strong>（当前已关闭自动跟随）。如确认为服务商更换 IP，可点击下方按钮同步。</p>
                        @endif
                        <form method="post" action="{{ route('vps.sync-observed-address', $vps) }}">
                            @csrf
                            <button class="button button-primary" type="submit">立即同步为 {{ $vps->observed_ip }}</button>
                        </form>
                    @else
                        <p>Agent 当前从公网 IP <strong class="tabular">{{ $vps->observed_ip }}</strong> 通信，与公网查询解析到的 <span class="tabular">{{ $vps->network_snapshot['ip'] ?? '—' }}</span> 不一致。域名地址不会自动改写，如服务器已更换 IP 请更新 DNS 解析。</p>
                    @endif
                </div>
            @endif
            <p class="page-note">VPS 地址修改后，继承该地址的节点订阅随之变化；使用连接地址覆盖的节点不变。保存时会提示影响数量并记录审计。</p>
        </section>
        <aside class="panel guide-panel">
            <div class="section-heading">
                <h2>VPS 状态</h2>
                <span @class(['badge', 'badge-active' => $vps->is_active, 'badge-inactive' => ! $vps->is_active])>{{ $vps->is_active ? '已启用' : '已停用' }}</span>
            </div>
            <form class="form-stack" method="post" action="{{ route('vps.status', $vps) }}">
                @csrf
                @method('patch')
                <input type="hidden" name="is_active" value="{{ $vps->is_active ? '0' : '1' }}">
                <div class="form-actions">
                    <button @class(['button', 'button-danger' => $vps->is_active, 'button-secondary' => ! $vps->is_active]) type="submit">{{ $vps->is_active ? '停用 VPS' : '启用 VPS' }}</button>
                </div>
            </form>
            @if ($vps->is_active)
                <p class="field-hint">停用 VPS 会同时停用其下全部已启用节点（当前 {{ $activeNodesCount }} 个），节点配置、端口与历史流量会保留，成员订阅将不再下发这些节点。</p>
            @else
                <p class="field-hint">该 VPS 已停用，无法新建或启用其下节点。重新启用 VPS 不会自动恢复原节点，请按需逐个手动启用。</p>
            @endif
            <h2>部署边界</h2>
            <p class="page-note">每个节点独立部署、独立密钥、独立队列与计量。面板只保存配置，不执行 SSH 或远程安装；在 VPS 上按节点部署说明执行安装命令。</p>
            <p class="page-note">同一 VPS 内的端口占用按协议传输区分：TCP 节点之间、UDP 节点之间不能同号，同号 TCP 与 UDP 可以并存。停用节点仍保留端口。</p>
        </aside>
    </div>

    @include('vps.network')

    @include('vps.unlock')

    @include('vps.probe')

    @include('vps.upgrade')

    <section class="panel list-panel" aria-label="所属节点">
        <div class="list-toolbar">
            <h2>所属节点 <span class="count">{{ $vps->nodes->count() }}</span></h2>
            @if ($vps->is_active)
                <a class="button button-secondary" href="{{ route('vps.nodes.create', $vps) }}">＋ 新建节点</a>
            @else
                <span class="muted">VPS 已停用，启用后可新建节点</span>
            @endif
        </div>
        @if ($vps->nodes->isEmpty())
            <div class="empty-state">
                <span class="empty-symbol" aria-hidden="true">＋</span>
                <h3>此 VPS 还没有节点</h3>
                <p class="muted">{{ $vps->is_active ? '创建节点后配置协议、端口、访问组和密钥。' : '该 VPS 已停用，请先启用后再创建节点。' }}</p>
                @if ($vps->is_active)
                    <a class="button button-primary" href="{{ route('vps.nodes.create', $vps) }}">新建第一个节点</a>
                @endif
            </div>
        @else
            <div class="table-scroll" tabindex="0" role="region" aria-label="所属节点表格，可横向滚动">
                <table class="table-cards">
                    <thead><tr><th scope="col">节点 / 协议</th><th scope="col">连接</th><th scope="col">访问组</th><th scope="col">排序</th><th scope="col">配置状态</th><th scope="col">通信状态</th><th scope="col">系统</th><th scope="col"><span class="sr-only">操作</span></th></tr></thead>
                    <tbody>
                        @foreach ($vps->nodes as $node)
                            <tr>
                                <th scope="row"><strong class="table-name">{{ $node->name }}</strong><span class="muted block">{{ $node->protocol->label() }} · {{ strtoupper($node->transport) }}</span></th>
                                <td data-label="连接" class="tabular"><span class="table-cell-value">{{ str_contains($node->connectionAddress(), ':') ? '['.$node->connectionAddress().']' : $node->connectionAddress() }}:{{ $node->connectionPort() }}@if (! $node->connect_address)<span class="muted block">继承 VPS 地址</span>@else<span class="muted block">节点覆盖</span>@endif</span></td>
                                <td data-label="访问组"><span class="table-cell-value"><x-access-group-summary :groups="$node->accessGroups" /></span></td>
                                <td data-label="排序"><span class="table-cell-value">{{ $node->sort_order }}</span></td>
                                <td data-label="配置状态"><span class="table-cell-value"><span @class(['badge', 'badge-active' => $node->is_active, 'badge-inactive' => ! $node->is_active])>{{ $node->is_active ? '已启用' : '已停用' }}</span></span></td>
                                <td data-label="通信状态"><div class="table-cell-value"><x-node-communication :node="$node" /></div></td>
                                <td data-label="系统"><span class="table-cell-value"><x-node-system-status :node="$node" compact /></span></td>
                                <td class="table-actions-cell"><a class="table-action" href="{{ route('nodes.deploy', $node) }}" aria-label="部署 {{ $node->name }}">部署</a><a class="table-action" href="{{ route('nodes.edit', $node) }}" aria-label="编辑 {{ $node->name }}">编辑 →</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
    <p class="page-note">通信状态只依据面板收到的有效请求；连续 {{ \App\Models\Node::COMMUNICATION_TIMEOUT_SECONDS }} 秒未成功通信视为离线。刷新页面更新状态，通信在线不代表内核运行或代理可用。</p>
@endsection
