@php
    $timezone = $summary['settings']->business_timezone;
    $resetAt = $summary['weekly'] ? $summary['weekly_reset_at'] : $assignment?->next_reset_at;
@endphp
<section class="panel member-overview" aria-label="成员权益概览">
    <div class="section-heading">
        <h2>{{ $assignment?->planName() ?? '未分配套餐' }}</h2>
        <span @class(['badge', 'badge-active' => $summary['active'], 'badge-inactive' => ! $summary['active']])>{{ $summary['status'] }}</span>
    </div>
    <dl class="tabular">
        @if ($assignment)
            <div><dt>{{ $summary['weekly'] ? '本周已用' : '当前已用' }} / 额度</dt><dd>
                <x-traffic-amount :bytes="$summary['used_bytes']" /> /
                @if ($assignment->quotaBytes() === null)不限流量@else <x-traffic-amount :bytes="$assignment->quotaBytes()" /> @endif
            </dd></div>
            @if ($summary['five_hour'])
                <div><dt>5 小时剩余</dt><dd><x-traffic-amount :bytes="$summary['five_hour']['remaining']" /></dd></div>
            @endif
            <div><dt>有效期至（{{ $timezone }}）</dt><dd>{{ $assignment->revoked_at ? '已撤销' : ($assignment->expires_at?->setTimezone($timezone)->format('Y-m-d H:i') ?? '长期有效') }}</dd></div>
            <div><dt>下次重置（{{ $timezone }}）</dt><dd>{{ $assignment->revoked_at ? '已撤销' : ($resetAt?->setTimezone($timezone)->format('Y-m-d') ?? ($summary['effective_reset_mode'] === \App\Enums\ResetMode::Never ? '不自动重置' : '待首次检查')) }}</dd></div>
        @endif
        <div><dt>访问凭证</dt><dd>{{ $hasCredential ? '已生成' : '尚未生成' }}</dd></div>
    </dl>
</section>
