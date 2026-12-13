@extends('layouts.app')
@section('title', '套餐模板')
@section('description', '维护共享套餐的默认额度与重置规则。')

@section('header-action')
    <a class="button button-primary" href="{{ route('plans.create') }}">＋ 新建模板</a>
@endsection

@section('content')
    <section class="panel list-panel" aria-label="套餐模板列表">
        <div class="list-toolbar">
            <h2>套餐模板 <span class="count">{{ $plans->total() }}</span></h2>
        </div>
        <div class="table-scroll" tabindex="0" role="region" aria-label="套餐模板表格，可横向滚动">
            <table class="table-cards">
                <thead><tr><th scope="col">模板名称</th><th scope="col">默认额度</th><th scope="col">重置方式</th><th scope="col">默认访问组</th><th scope="col">状态</th><th scope="col"><span class="sr-only">操作</span></th></tr></thead>
                <tbody>
                    @forelse ($plans as $plan)
                        <tr>
                            <th scope="row"><strong class="table-name">{{ $plan->name }}</strong></th>
                            <td data-label="默认额度" class="tabular">
                                <span class="table-cell-value">
                                    @if ($plan->reset_mode === \App\Enums\ResetMode::WeeklyMonday)
                                        每周 {{ $plan->quota_gib }} GiB
                                        @if ($plan->five_hour_quota_gib !== null)
                                            · 5 小时 {{ $plan->five_hour_quota_gib }} GiB
                                        @endif
                                    @else
                                        {{ $plan->quota_gib === null ? '不限流量' : $plan->quota_gib.' GiB' }}
                                    @endif
                                </span>
                            </td>
                            <td data-label="重置方式"><span class="table-cell-value">{{ $plan->reset_mode->label() }}</span></td>
                            <td data-label="默认访问组"><span class="table-cell-value"><x-access-group-summary :groups="$plan->accessGroups" /></span></td>
                            <td data-label="状态"><span class="table-cell-value"><span @class(['badge', 'badge-active' => $plan->is_active, 'badge-inactive' => ! $plan->is_active])>{{ $plan->is_active ? '已启用' : '已停用' }}</span></span></td>
                            <td class="table-actions-cell"><a class="table-action" href="{{ route('plans.edit', $plan) }}" aria-label="编辑 {{ $plan->name }}">编辑 →</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="empty-state">
                            <span class="empty-symbol" aria-hidden="true">＋</span>
                            <h3>还没有套餐模板</h3>
                            <p class="muted">先设置默认额度与重置规则，方便之后配发成员套餐。</p>
                            <a class="button button-secondary" href="{{ route('plans.create') }}">新建第一个模板</a>
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($plans->hasPages())
            <nav class="pagination" aria-label="套餐模板分页">
                <p class="muted">第 {{ $plans->currentPage() }} / {{ $plans->lastPage() }} 页 · 共 {{ $plans->total() }} 个模板</p>
                <div>
                    @if ($plans->previousPageUrl())<a class="button button-secondary" href="{{ $plans->previousPageUrl() }}">上一页</a>@endif
                    @if ($plans->nextPageUrl())<a class="button button-secondary" href="{{ $plans->nextPageUrl() }}">下一页</a>@endif
                </div>
            </nav>
        @endif
    </section>
    <p class="page-note">1 GiB = 1024³ 字节。0 GiB 表示没有可用流量；不限流量表示不设额度上限。</p>
@endsection
