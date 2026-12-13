@extends('layouts.app')
@php
    $quotaBytes = $assignment?->quotaBytes();
    $usagePercent = $quotaBytes === null ? null : ($quotaBytes > 0 ? round(min(100, $usedBytes / $quotaBytes * 100), 1) : 100);
@endphp
@section('title', $isSelf ? '我的用量' : '成员权益与用量')
@section('description', $isSelf ? '查看当前额度、已用流量和下次重置日期。' : $member->name.' · '.$member->username)

@section('header-action')
    <div class="form-actions">
        @if ($isSelf && ! auth()->user()->is_admin)
            <a class="button button-primary" href="{{ route('subscription.show') }}">我的订阅</a>
        @endif
        <a class="button button-secondary" href="{{ route('traffic.history', $isSelf ? [] : ['user_id' => $member->id]) }}">历史流量</a>
    @if (! $isSelf)
            <a class="button button-primary" href="{{ route('members.assignment.edit', $member) }}">{{ $assignment ? '管理套餐与额度' : '分配套餐' }}</a>
            <a class="button button-secondary" href="{{ route('members.edit', $member) }}">返回成员管理</a>
    @endif
    </div>
@endsection

@section('content')
    <section class="panel usage-hero" aria-label="剩余额度与分配状态">
        <div class="section-heading">
            <h2>{{ $summary['weekly'] ? '周期额度' : '剩余额度' }}</h2>
            <span @class(['badge', 'badge-active' => $active, 'badge-inactive' => ! $active])>{{ $status }}</span>
        </div>
        @if ($summary['weekly'])
            @include('usage.weekly')
        @else
            <div class="usage-balance">
                @if (! $assignment)
                    <span>—</span>
                @elseif ($quotaBytes === null)
                    <span>不限流量</span>
                @else
                    <x-traffic-amount :bytes="$remainingBytes" :raw="true" />
                @endif
            </div>
            <p class="usage-description muted">{{ $description }}</p>
            @if ($usagePercent !== null)
                <div class="usage-progress-heading"><span>本周期已使用</span><strong>{{ number_format($usagePercent, 1) }}%</strong></div>
                <progress id="quota-usage" class="usage-progress" max="100" value="{{ $usagePercent }}" aria-label="本周期额度使用比例">{{ number_format($usagePercent, 1) }}%</progress>
            @endif
            @if ($assignment)
                <p class="field-hint">套餐额度：{{ $quotaBytes === null ? '不限流量' : number_format($quotaBytes / \App\Models\MemberAssignment::BYTES_PER_GIB, 2, '.', ',').' GiB' }}。剩余按额度减去上传与下载计算，最低为 0。</p>
            @endif
        @endif
    </section>

    @if ($assignment)
        <div class="usage-metrics">
            @foreach (['当前已用' => $usedBytes, '上传' => $summary['upload_bytes'], '下载' => $summary['download_bytes']] as $label => $bytes)
                <section @class(['panel', 'usage-metric-total' => $label === '当前已用']) aria-label="{{ $label }}">
                    <h2>{{ $label }}</h2>
                    <div class="usage-value"><x-traffic-amount :bytes="$bytes" :raw="$label !== '当前已用'" /></div>
                    @if ($label === '当前已用')<p class="field-hint">上传 + 下载</p>@endif
                </section>
            @endforeach
        </div>
        <div class="content-grid">
            <section class="panel">
                <h2>当前分配</h2>
                <dl class="detail-list">
                    <div><dt>套餐</dt><dd>{{ $assignment->planName() }}</dd></div>
                    <div><dt>访问组</dt><dd><x-access-group-summary :groups="$assignment->plan->accessGroups" /></dd></div>
                    <div><dt>重置规则</dt><dd>{{ $assignment->resetMode()->label() }}{{ $assignment->resetMode() === \App\Enums\ResetMode::SiteDefault ? '（'.$effectiveResetMode->label().'）' : '' }}</dd></div>
                    @unless ($summary['weekly'])
                        <div><dt>下次重置日期</dt><dd>{{ $assignment->next_reset_at?->setTimezone($settings->business_timezone)->format('Y-m-d') ?? ($assignment->revoked_at ? '已撤销' : ($effectiveResetMode === \App\Enums\ResetMode::Never ? '不自动重置' : '待首次检查')) }}@if ($resetDue)<br><span class="accent">已到期，待检查</span>@endif</dd></div>
                    @endunless
                    <div><dt>分配开始</dt><dd class="tabular">{{ $assignment->assigned_at->setTimezone($settings->business_timezone)->format('Y-m-d H:i') }}</dd></div>
                    <div><dt>有效期至</dt><dd class="tabular">{{ $assignment->expires_at?->setTimezone($settings->business_timezone)->format('Y-m-d H:i') ?? '长期有效' }}</dd></div>
                </dl>
                <p class="field-hint">日期与时间使用 {{ $settings->business_timezone }}。@unless ($summary['weekly'])自动重置按日期到期，每小时检查，实际清零可能稍晚。@endunless</p>
            </section>
            <aside class="panel guide-panel">
                <h2>用量说明</h2>
                <ol class="guide-steps">
                    <li><strong>上传与下载相加</strong><span class="muted">1 GiB = 1024³ 字节，GiB 数值保留两位小数；{{ $summary['weekly'] ? '上传、下载' : '上传、下载与剩余' }}同时展示原始字节数。</span></li>
                    <li><strong>剩余与有效期</strong><span class="muted">账号停用、分配到期或撤销时，账面剩余暂不可用；不限流量也受这些状态限制。</span></li>
                    <li><strong>重置与联系管理员</strong><span class="muted">不自动重置的额度由管理员手动管理。需要调整额度或有效期时，请联系管理员。</span></li>
                </ol>
            </aside>
        </div>
    @endif
@endsection
