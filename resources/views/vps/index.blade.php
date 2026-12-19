@extends('layouts.app')
@section('title', 'VPS 管理')
@section('description', '先登记承载节点的服务器，再在每台 VPS 下创建多个节点。')

@section('header-action')
    <div class="form-actions">
        <a class="button button-secondary" href="{{ route('nodes.index') }}">全部节点</a>
        <a class="button button-secondary" href="{{ route('vps.outbound-rules.edit') }}">全局出站规则</a>
        <a class="button button-primary" href="{{ route('vps.create') }}">＋ 新建 VPS</a>
    </div>
@endsection

@section('content')
    <section class="panel list-panel" aria-label="VPS 列表">
        <div class="list-toolbar">
            <h2>VPS <span class="count">{{ $vps->total() }}</span></h2>
            <search>
                <form class="search-form" method="get" action="{{ route('vps.index') }}">
                    <label class="sr-only" for="vps-status-filter">按状态筛选</label>
                    <select id="vps-status-filter" name="status">
                        <option value="active" @selected($selectedStatus === 'active')>已启用</option>
                        <option value="inactive" @selected($selectedStatus === 'inactive')>已停用</option>
                        <option value="all" @selected($selectedStatus === 'all')>全部状态</option>
                    </select>
                    <button class="button button-secondary" type="submit">筛选</button>
                </form>
            </search>
        </div>
        <div class="table-scroll" tabindex="0" role="region" aria-label="VPS 表格，可横向滚动">
            <table class="table-cards">
                <thead><tr><th scope="col">VPS / 公网地址</th><th scope="col">备注</th><th scope="col">节点</th><th scope="col">通信正常 / 总数</th><th scope="col"><span class="sr-only">操作</span></th></tr></thead>
                <tbody>
                    @forelse ($vps as $item)
                        <tr>
                            <th scope="row">
                                <div class="table-title-row">
                                    <strong class="table-name">{{ $item->name }}</strong>
                                    <span @class(['badge', 'badge-active' => $item->is_active, 'badge-inactive' => ! $item->is_active])>{{ $item->is_active ? '已启用' : '已停用' }}</span>
                                    @if ($item->hasObservedIpMismatch())
                                        <span class="badge badge-warning">IP 变动</span>
                                    @endif
                                </div>
                                <span class="muted block tabular">{{ $item->public_address }}</span>
                                @if ($item->hasObservedIpMismatch())
                                    <span class="muted block tabular">观测：{{ $item->observed_ip }}</span>
                                @endif
                            </th>
                            <td data-label="备注"><span class="table-cell-value">{{ $item->notes ?: '—' }}</span></td>
                            <td data-label="节点"><span class="table-cell-value">{{ $item->nodes_count }}</span></td>
                            <td data-label="通信正常 / 总数"><span class="table-cell-value">{{ $item->communicating_nodes_count }} / {{ $item->nodes_count }}</span></td>
                            <td class="table-actions-cell"><a class="table-action" href="{{ route('vps.show', $item) }}" aria-label="查看 {{ $item->name }}">详情 →</a><a class="table-action" href="{{ route('vps.show', $item) }}#network" aria-label="查看 {{ $item->name }} 的网络体检">网络体检</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="empty-state">
                            <span class="empty-symbol" aria-hidden="true">＋</span>
                            <h3>
                                @if ($selectedStatus === 'active')
                                    没有已启用的 VPS
                                @elseif ($selectedStatus === 'inactive')
                                    没有已停用的 VPS
                                @else
                                    还没有 VPS
                                @endif
                            </h3>
                            <p class="muted">
                                @if ($selectedStatus !== 'all')
                                    可切换到「全部状态」查看停用或全部 VPS，或登记新的服务器。
                                @else
                                    先登记承载节点的服务器，再进入详情页创建节点。
                                @endif
                            </p>
                            <div class="form-actions">
                                @if ($selectedStatus !== 'all')
                                    <a class="button button-secondary" href="{{ route('vps.index', ['status' => 'all']) }}">查看全部 VPS</a>
                                @endif
                                <a class="button button-primary" href="{{ route('vps.create') }}">创建 VPS</a>
                            </div>
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($vps->hasPages())
            <nav class="pagination" aria-label="VPS 分页">
                <p class="muted">第 {{ $vps->currentPage() }} / {{ $vps->lastPage() }} 页 · 共 {{ $vps->total() }} 台 VPS</p>
                <div>
                    @if ($vps->previousPageUrl())<a class="button button-secondary" href="{{ $vps->previousPageUrl() }}">上一页</a>@endif
                    @if ($vps->nextPageUrl())<a class="button button-secondary" href="{{ $vps->nextPageUrl() }}">下一页</a>@endif
                </div>
            </nav>
        @endif
    </section>
    <p class="page-note">VPS 公网地址是所属节点的默认连接地址。保存时不探测；可在网络体检查看公网查询和 VPS 实测。</p>
@endsection
