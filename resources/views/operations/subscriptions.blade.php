@extends('layouts.app')

@section('title', '订阅请求')
@section('description', '查看订阅下发结果和来源。')

@section('header-action')
    <a class="button button-secondary" href="{{ route('operations.index') }}">返回操作审计</a>
@endsection

@section('content')
    <section class="panel" aria-label="查询条件">
        <form method="get" action="{{ route('operations.subscriptions') }}" class="form-stack">
            <x-field name="member" label="会员编号" type="number" :value="$member" min="1" />
            <div class="form-actions">
                <button class="button button-primary" type="submit">查询记录</button>
                <a class="button button-secondary" href="{{ route('operations.subscriptions') }}">查看全部</a>
            </div>
        </form>
    </section>
    <section class="panel list-panel" aria-label="订阅请求列表">
        <div class="list-toolbar"><span class="muted">{{ $timezone }} · 共 {{ $records->total() }} 条</span></div>
        <div class="table-scroll" role="region" aria-label="订阅请求表格" tabindex="0">
            <table>
                <thead><tr><th scope="col">时间</th><th scope="col">会员</th><th scope="col">入口</th><th scope="col">客户端格式</th><th scope="col">状态</th><th scope="col">来源 IP</th><th scope="col">User-Agent</th></tr></thead>
                <tbody>
                    @forelse ($records as $record)
                        <tr>
                            <td class="tabular">{{ \Carbon\CarbonImmutable::parse($record->requested_at, 'UTC')->setTimezone($timezone)->format('Y-m-d H:i:s') }}</td>
                            <td>{{ $record->username ?? '未识别' }}@if ($record->user_id)<span class="table-username muted">#{{ $record->user_id }}</span>@endif</td>
                            <td>{{ $record->is_legacy ? '兼容链接' : '标准链接' }}</td>
                            <td>{{ $record->format ?? '—' }}</td>
                            <td class="tabular">{{ $record->status }}</td>
                            <td class="tabular">{{ $record->ip_address ?? '—' }}</td>
                            <td class="break-all">{{ $record->user_agent ?: '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="empty-state">没有订阅请求记录。</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $records->links() }}
    </section>
@endsection
