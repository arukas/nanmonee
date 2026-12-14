@extends('layouts.app')
@php($context = \App\View\Components\MemberNavigation::context(request()))
@section('title', '成员管理')
@section('description', '配发账号，管理成员的访问权限。')

@section('header-action')
    <a class="button button-primary" href="{{ route('members.create', $context) }}">＋ 配发账号</a>
@endsection

@section('content')
    <section class="panel list-panel" aria-label="成员列表">
        <div class="list-toolbar">
            <h2>成员列表 <span class="count">{{ $members->total() }}</span></h2>
            <search>
                <form class="search-form" method="get" action="{{ route('members.index') }}">
                    <label class="sr-only" for="q">搜索账号或名称</label>
                    <input id="q" name="q" type="search" value="{{ $query }}" maxlength="50" placeholder="搜索账号或名称">
                    <button class="button button-secondary" type="submit">搜索</button>
                    @if ($query !== '')<a class="clear-search" href="{{ route('members.index') }}">清除</a>@endif
                </form>
            </search>
        </div>
        <div class="table-scroll" tabindex="0" role="region" aria-label="成员表格，可横向滚动">
            <table class="table-cards">
                <thead><tr><th scope="col">成员</th><th scope="col">套餐</th><th scope="col">到期时间（{{ $businessTimezone }}）</th><th scope="col">账号状态</th><th scope="col">密码状态</th><th scope="col">配发日期（UTC）</th><th scope="col"><span class="sr-only">操作</span></th></tr></thead>
                <tbody>
                    @forelse ($members as $member)
                        @php($assignment = $member->assignment)
                        @php($isExpired = $assignment && ! $assignment->revoked_at && $assignment->expires_at?->lte(now()))
                        <tr>
                            <th scope="row"><strong class="table-name">{{ $member->name }}</strong><span class="muted table-username">{{ $member->username }}</span></th>
                            <td data-label="套餐">
                                <span class="table-cell-value">
                                    @if (! $assignment)
                                        <span class="muted">未分配</span>
                                    @else
                                        <span>{{ $assignment->planName() }}</span>
                                        @if ($assignment->revoked_at)
                                            <span class="badge badge-inactive">已撤销</span>
                                        @endif
                                    @endif
                                </span>
                            </td>
                            <td data-label="到期时间" class="tabular">
                                <span class="table-cell-value">
                                    @if (! $assignment || $assignment->revoked_at)
                                        <span class="muted">—</span>
                                    @elseif (! $assignment->expires_at)
                                        <span class="muted">长期有效</span>
                                    @else
                                        <span>{{ $assignment->expires_at->setTimezone($businessTimezone)->format('Y-m-d H:i') }}</span>
                                        @if ($isExpired)
                                            <span class="badge badge-inactive">已到期</span>
                                        @endif
                                    @endif
                                </span>
                            </td>
                            <td data-label="账号状态"><span class="table-cell-value"><span @class(['badge', 'badge-active' => $member->is_active, 'badge-inactive' => ! $member->is_active])>{{ $member->is_active ? '正常' : '已停用' }}</span></span></td>
                            <td data-label="密码状态"><span @class(['table-cell-value', 'muted' => ! $member->must_change_password, 'accent' => $member->must_change_password])>{{ $member->must_change_password ? '使用初始密码' : '已自行修改' }}</span></td>
                            <td data-label="配发日期（UTC）" class="muted tabular"><span class="table-cell-value">{{ $member->created_at->format('Y-m-d') }}</span></td>
                            <td class="table-actions-cell"><a class="table-action" href="{{ route('members.edit', ['member' => $member, ...$context]) }}" aria-label="管理 {{ $member->name }}">管理 →</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty-state">
                            <span class="empty-symbol" aria-hidden="true">＋</span>
                            <h3>{{ $query !== '' ? '没有找到匹配的成员' : '还没有成员' }}</h3>
                            <p class="muted">{{ $query !== '' ? '试试其他账号或名称。' : '配发第一个账号，邀请熟悉的人加入。' }}</p>
                            @if ($query === '')<a class="button button-secondary" href="{{ route('members.create', $context) }}">配发第一个账号</a>@endif
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($members->hasPages())
            <nav class="pagination" aria-label="成员列表分页">
                <p class="muted">第 {{ $members->currentPage() }} / {{ $members->lastPage() }} 页 · 共 {{ $members->total() }} 位成员</p>
                <div>
                    @if ($members->previousPageUrl())<a class="button button-secondary" href="{{ $members->previousPageUrl() }}">上一页</a>@endif
                    @if ($members->nextPageUrl())<a class="button button-secondary" href="{{ $members->nextPageUrl() }}">下一页</a>@endif
                </div>
            </nav>
        @endif
    </section>
    <p class="page-note">账号仅由管理员配发。成员可以继续使用初始密码，也可以自行修改。</p>
@endsection
