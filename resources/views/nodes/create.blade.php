@extends('layouts.app')
@section('title', '选择 VPS')
@section('description', '节点必须属于一台 VPS；先选择服务器，再填写节点参数。')

@section('header-action')
    <div class="form-actions">
        <a class="button button-secondary" href="{{ route('nodes.index') }}">返回全部节点</a>
        <a class="button button-secondary" href="{{ route('vps.create') }}">＋ 新建 VPS</a>
    </div>
@endsection

@section('content')
    <section class="panel list-panel" aria-label="选择 VPS">
        <div class="list-toolbar"><h2>选择节点所属 VPS</h2><p class="muted">一台 VPS 可以承载多个相同或不同协议的节点。</p></div>
        @if ($vpsList->isEmpty())
            <div class="empty-state">
                <span class="empty-symbol" aria-hidden="true">＋</span><h3>还没有 VPS</h3>
                <p class="muted">请先登记承载节点的服务器，再创建节点。</p>
                <a class="button button-primary" href="{{ route('vps.create') }}">创建第一个 VPS</a>
            </div>
        @else
            <div class="table-scroll" tabindex="0" role="region" aria-label="VPS 列表，可横向滚动">
                <table class="table-cards">
                    <thead><tr><th scope="col">VPS</th><th scope="col">公网地址</th><th scope="col">节点数</th><th scope="col"><span class="sr-only">操作</span></th></tr></thead>
                    <tbody>
                        @foreach ($vpsList as $vps)
                            <tr>
                                <th scope="row"><strong class="table-name">{{ $vps->name }}</strong></th>
                                <td data-label="公网地址" class="tabular"><span class="table-cell-value">{{ $vps->public_address }}</span></td>
                                <td data-label="节点数"><span class="table-cell-value">{{ $vps->nodes_count }}</span></td>
                                <td class="table-actions-cell"><a class="table-action" href="{{ route('vps.nodes.create', $vps) }}" aria-label="在 {{ $vps->name }} 下新建节点">在此新建节点 →</a></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
    <p class="page-note">节点创建后不能更换所属 VPS 或协议；需要迁移时请停用旧节点并在目标 VPS 新建，旧节点账本与审计继续保留。</p>
@endsection
