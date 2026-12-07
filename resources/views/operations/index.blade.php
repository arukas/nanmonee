@extends('layouts.app')

@section('title', $failures ? '任务失败记录' : '操作审计')
@section('description', $failures ? '查看当前队列失败与计划任务失败摘要。' : '按对象、操作与日期追溯已保存的变更。')

@section('header-action')
    <div class="form-actions">
        <a class="button button-secondary" href="{{ route('operations.subscriptions') }}">订阅请求</a>
        <a class="button button-secondary" href="{{ route($failures ? 'operations.index' : 'operations.failures') }}">{{ $failures ? '查看操作审计' : '查看任务失败' }}</a>
    </div>
@endsection

@section('content')
    @php($types = $failures ? ['queue' => '队列任务', 'schedule' => '计划任务'] : array_map(fn ($source) => $source[2], \App\Services\OperationHistory::SOURCES))
    <section class="panel" aria-label="查询条件">
        <form method="get" action="{{ route($failures ? 'operations.failures' : 'operations.index') }}" class="form-stack">
            <div class="traffic-filters">
                <div class="field">
                    <label for="type">{{ $failures ? '任务类型' : '对象类型' }}</label>
                    <select id="type" name="type" aria-invalid="{{ $errors->has('type') ? 'true' : 'false' }}">
                        <option value="">全部类型</option>
                        @foreach ($types as $value => $label)
                            <option value="{{ $value }}" @selected(old('type', $filters['type'] ?? '') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                @unless ($failures)
                    <x-field name="object_id" label="对象编号" type="number" :value="$filters['object_id'] ?? ''" hint="填写该类型的对象 ID，并同时选择对象类型；个人分配和成员凭证使用各自记录的编号。" />
                    <div class="field">
                        <label for="action">操作</label>
                        <select id="action" name="action" aria-invalid="{{ $errors->has('action') ? 'true' : 'false' }}">
                            <option value="">全部操作</option>
                            @foreach (\App\Services\OperationHistory::ACTIONS as $value => $label)
                                <option value="{{ $value }}" @selected(old('action', $filters['action'] ?? '') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                @endunless
                <x-field name="start" label="开始日期" type="date" :value="$filters['start'] ?? ''" />
                <x-field name="end" label="结束日期" type="date" :value="$filters['end'] ?? ''" />
            </div>
            <div class="form-actions">
                <button class="button button-primary" type="submit">查询记录</button>
                <a class="button button-secondary" href="{{ route($failures ? 'operations.failures' : 'operations.index') }}">重置筛选</a>
            </div>
        </form>
        <p class="page-note">日期包含首尾两天，按当前业务时区 {{ $timezone }} 查询和显示；留空查询全部时间。</p>
        @if ($failures)
            <p class="page-note">只显示失败时间、任务类别和记录编号。载荷、异常原文与凭证不展示。队列记录随重试或清理更新，计划任务成功重跑保留旧记录；调度器未运行、进程被强杀或记录存储不可用时可能没有记录。</p>
        @else
            <p class="page-note">系统自动重置与本地管理员命令会标为“系统 / 本地命令”。仅展示本模块启用后实际保存的记录，不补造历史账号操作。公告正文与秘密字段不展示。</p>
        @endif
    </section>

    @if (! $errors->any())
        <section class="panel list-panel subscription-section" aria-label="查询结果">
            <div class="list-toolbar"><h2>{{ $failures ? '失败摘要' : '变更记录' }}</h2><span class="muted">共 {{ $records->total() }} 条</span></div>
            <div class="table-scroll" role="region" aria-label="{{ $failures ? '失败摘要' : '变更记录' }}表格" tabindex="0">
                <table>
                    <thead><tr><th scope="col">时间</th><th scope="col">{{ $failures ? '任务' : '对象' }}</th><th scope="col">{{ $failures ? '失败摘要' : '操作' }}</th><th scope="col">{{ $failures ? '记录编号' : '操作者' }}</th>@unless ($failures)<th scope="col">变更</th>@endunless</tr></thead>
                    <tbody>
                        @forelse ($records as $record)
                            <tr>
                                <td class="tabular">{{ \Carbon\CarbonImmutable::parse($record->created_at, 'UTC')->setTimezone($timezone)->format('Y-m-d H:i:s') }}</td>
                                @if ($failures)
                                    <td>{{ $record->type === 'queue' ? '队列任务' : (\App\Services\OperationHistory::TASKS[$record->task] ?? '计划任务') }}</td>
                                    <td>{{ $record->type === 'queue' ? '队列执行失败' : '计划执行失败' }}。请按编号检查受保护的运行日志。</td>
                                    <td>{{ $types[$record->type] }} #{{ $record->id }}</td>
                                @else
                                    <td>{{ $types[$record->type] }} #{{ $record->object_id }}<span class="table-username muted">记录 #{{ $record->id }}</span></td>
                                    <td>{{ \App\Services\OperationHistory::ACTIONS[$record->action] ?? '其他操作' }}</td>
                                    <td>{{ $record->actor_username ?? '系统 / 本地命令' }}@if ($record->actor_id)<span class="table-username muted">账号 #{{ $record->actor_id }}</span>@endif</td>
                                    <td>
                                        <details class="operation-changes"><summary>查看变更</summary>
                                            @forelse ($record->changes as $label => [$before, $after])
                                                <div><strong>{{ $label }}</strong><br><span class="muted">变更前：</span>{{ $before }}<br><span class="muted">变更后：</span>{{ $after }}</div>
                                            @empty
                                                <p class="muted">没有可展示的字段变更。</p>
                                            @endforelse
                                        </details>
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr><td colspan="{{ $failures ? 4 : 5 }}" class="empty-state">{{ $failures ? '当前条件下没有任务失败记录；这不代表调度器或 worker 正在运行。' : '当前条件下没有操作记录。' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($records->hasPages())
                <nav class="pagination" aria-label="记录分页">
                    <p class="muted">第 {{ $records->currentPage() }} / {{ $records->lastPage() }} 页 · 共 {{ $records->total() }} 条</p>
                    <div>
                        @if ($records->previousPageUrl())<a class="button button-secondary" href="{{ $records->previousPageUrl() }}">上一页</a>@endif
                        @if ($records->nextPageUrl())<a class="button button-secondary" href="{{ $records->nextPageUrl() }}">下一页</a>@endif
                    </div>
                </nav>
            @endif
        </section>
    @endif
@endsection
