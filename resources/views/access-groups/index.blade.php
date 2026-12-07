@extends('layouts.app')
@section('title', '访问组')
@section('description', '维护节点使用权限的分组。')

@section('header-action')
    <a class="button button-primary" href="{{ route('access-groups.create') }}">＋ 新建访问组</a>
@endsection

@section('content')
    <section class="panel list-panel" aria-label="访问组列表">
        <div class="list-toolbar">
            <h2>访问组 <span class="count">{{ $accessGroups->total() }}</span></h2>
        </div>
        <div class="table-scroll" tabindex="0" role="region" aria-label="访问组表格，可横向滚动">
            <table class="table-cards">
                <thead><tr><th scope="col">组名称</th><th scope="col">状态</th><th scope="col"><span class="sr-only">操作</span></th></tr></thead>
                <tbody>
                    @forelse ($accessGroups as $accessGroup)
                        <tr>
                            <th scope="row"><strong class="table-name">{{ $accessGroup->name }}</strong></th>
                            <td data-label="状态"><span class="table-cell-value"><span @class(['badge', 'badge-active' => $accessGroup->is_active, 'badge-inactive' => ! $accessGroup->is_active])>{{ $accessGroup->is_active ? '已启用' : '已停用' }}</span></span></td>
                            <td class="table-actions-cell"><a class="table-action" href="{{ route('access-groups.edit', $accessGroup) }}" aria-label="编辑 {{ $accessGroup->name }}">编辑 →</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="empty-state">
                            <span class="empty-symbol" aria-hidden="true">＋</span>
                            <h3>还没有访问组</h3>
                            <p class="muted">先创建分组，方便后续配置成员可以使用的节点范围。</p>
                            <a class="button button-secondary" href="{{ route('access-groups.create') }}">新建第一个访问组</a>
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($accessGroups->hasPages())
            <nav class="pagination" aria-label="访问组分页">
                <p class="muted">第 {{ $accessGroups->currentPage() }} / {{ $accessGroups->lastPage() }} 页 · 共 {{ $accessGroups->total() }} 个访问组</p>
                <div>
                    @if ($accessGroups->previousPageUrl())<a class="button button-secondary" href="{{ $accessGroups->previousPageUrl() }}">上一页</a>@endif
                    @if ($accessGroups->nextPageUrl())<a class="button button-secondary" href="{{ $accessGroups->nextPageUrl() }}">下一页</a>@endif
                </div>
            </nav>
        @endif
    </section>
    <p class="page-note">不再使用的组可停用，已有绑定和操作记录会保留。套餐与个人分配可选择访问组，真实节点授权尚未接入。</p>
@endsection
