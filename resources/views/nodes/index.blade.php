@extends('layouts.app')
@section('title', '全部节点')
@section('description', '跨 VPS 查看节点；新建节点请先在对应 VPS 下创建。')

@section('header-action')
    <div class="form-actions">
        <a class="button button-secondary" href="{{ route('vps.index') }}">VPS 管理</a>
        <a class="button button-primary" href="{{ route('nodes.create') }}">＋ 新建节点</a>
    </div>
@endsection

@section('content')
    <section class="panel list-panel" aria-label="节点列表">
        <div class="list-toolbar">
            <h2>节点 <span class="count">{{ $nodes->total() }}</span></h2>
            <search>
                <form class="search-form" method="get" action="{{ route('nodes.index') }}">
                    <label class="sr-only" for="status-filter">按状态筛选</label>
                    <select id="status-filter" name="status">
                        <option value="active" @selected($selectedStatus === 'active')>已启用</option>
                        <option value="inactive" @selected($selectedStatus === 'inactive')>已停用</option>
                        <option value="all" @selected($selectedStatus === 'all')>全部状态</option>
                    </select>
                    <label class="sr-only" for="vps-filter">按 VPS 筛选</label>
                    <select id="vps-filter" name="vps_id">
                        <option value="">全部 VPS</option>
                        @foreach ($vpsList as $vps)
                            <option value="{{ $vps->id }}" @selected($selectedVps === $vps->id)>{{ $vps->name }} · {{ $vps->public_address }}@if (! $vps->is_active)（已停用）@endif</option>
                        @endforeach
                    </select>
                    <button class="button button-secondary" type="submit">筛选</button>
                </form>
            </search>
        </div>
        <div class="table-scroll" tabindex="0" role="region" aria-label="节点表格">
            <table class="table-cards node-table">
                <thead><tr><th scope="col">节点 / 协议</th><th scope="col">VPS / 访问组</th><th scope="col">实际连接地址</th><th scope="col">通信状态</th><th scope="col">系统 / Agent</th><th scope="col"><span class="sr-only">操作</span></th></tr></thead>
                <tbody>
                    @forelse ($nodes as $node)
                        <tr>
                            <th scope="row">
                                <div class="table-title-row">
                                    <div class="table-title-main">
                                        <strong class="table-name">{{ $node->name }}</strong>
                                        <span class="node-multiplier tabular" title="流量倍率">{{ $node->traffic_multiplier }}x</span>
                                    </div>
                                    <span @class(['badge', 'badge-active' => $node->is_active, 'badge-inactive' => ! $node->is_active])>{{ $node->is_active ? '已启用' : '已停用' }}</span>
                                </div>
                                <span class="muted block">{{ $node->protocol->label() }} · {{ strtoupper($node->transport) }}</span>
                                <span class="muted block tabular">排序 {{ $node->sort_order }}</span>
                            </th>
                            <td data-label="VPS / 访问组"><span class="table-cell-value"><a class="table-action" href="{{ route('vps.show', $node->vps) }}">{{ $node->vps->name }}</a><span class="muted block"><x-access-group-summary :groups="$node->accessGroups" /></span></span></td>
                            <td data-label="实际连接地址" class="tabular"><span class="table-cell-value">{{ str_contains($node->connectionAddress(), ':') ? '['.$node->connectionAddress().']' : $node->connectionAddress() }}:{{ $node->connectionPort() }}@if (! $node->connect_address)<span class="muted block">继承 VPS 地址</span>@else<span class="muted block">节点覆盖</span>@endif</span></td>
                            <td data-label="通信状态"><div class="table-cell-value"><x-node-communication :node="$node" /></div></td>
                            <td data-label="系统 / Agent"><span class="table-cell-value"><x-node-system-status :node="$node" compact /><span class="muted block tabular">Agent {{ $node->systemStatus->agent_version ?? '—' }} · 目标 {{ $node->vps->nodeRelease?->version ?? '未指定' }}</span></span></td>
                            <td class="table-actions-cell"><a class="table-action" href="{{ route('nodes.edit', $node) }}" aria-label="编辑 {{ $node->name }}">编辑</a><a class="table-action" href="{{ route('nodes.deploy', $node) }}" aria-label="部署 {{ $node->name }}">部署 →</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="empty-state">
                            <span class="empty-symbol" aria-hidden="true">＋</span>
                            <h3>@if ($selectedStatus === 'active'){{ $selectedVps ? '该 VPS 没有已启用的节点' : '没有已启用的节点' }}@elseif ($selectedStatus === 'inactive'){{ $selectedVps ? '该 VPS 没有已停用的节点' : '没有已停用的节点' }}@else{{ $selectedVps ? '该 VPS 还没有节点' : '还没有节点配置' }}@endif</h3>
                            <p class="muted">@if ($selectedStatus !== 'all')可切换到「全部状态」查看停用或全部节点，或在 VPS 详情页添加新节点。@else先创建 VPS，再在 VPS 详情页添加节点。@endif</p>
                            <div class="form-actions">
                                @if ($selectedStatus !== 'all')
                                    <a class="button button-secondary" href="{{ route('nodes.index', array_filter(['vps_id' => $selectedVps, 'status' => 'all'])) }}">查看全部节点</a>
                                @endif
                                <a class="button button-secondary" href="{{ route('vps.index') }}">前往 VPS 管理</a>
                            </div>
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($nodes->hasPages())
            <nav class="pagination" aria-label="节点分页">
                <p class="muted">第 {{ $nodes->currentPage() }} / {{ $nodes->lastPage() }} 页 · 共 {{ $nodes->total() }} 个节点</p>
                <div>
                    @if ($nodes->previousPageUrl())<a class="button button-secondary" href="{{ $nodes->previousPageUrl() }}">上一页</a>@endif
                    @if ($nodes->nextPageUrl())<a class="button button-secondary" href="{{ $nodes->nextPageUrl() }}">下一页</a>@endif
                </div>
            </nav>
        @endif
    </section>
    <p class="page-note">通信状态只依据面板收到的有效请求；默认每 60 秒同步，连续 {{ \App\Models\Node::COMMUNICATION_TIMEOUT_SECONDS }} 秒未成功通信视为离线。刷新页面更新状态。通信在线不代表内核运行或代理可用。</p>
    <p class="page-note">排序数值越小越靠前，相同数值按节点编号排列。配置启停不表示实时连接状态；配置与有效用户默认每 60 秒同步并批次上报，用量以面板确认入账为准。停用保留配置、访问组和操作记录。</p>
@endsection
