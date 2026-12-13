@php
    $timezone = $settings->business_timezone;
    $limits = ['本周' => [
        'quota' => $assignment->quotaBytes(),
        'used' => $summary['used_bytes'],
        'remaining' => $summary['remaining_bytes'],
        'resets_at' => $summary['weekly_reset_at'],
    ]];
    if ($summary['five_hour'] !== null) {
        $limits['5 小时'] = $summary['five_hour'];
    }
@endphp
@if (! $summary['active'])
    <p class="usage-description muted">{{ $summary['description'] }}</p>
@endif
@foreach ($limits as $label => $limit)
    <div class="usage-progress-heading">
        <span>{{ $label }}额度 · 已用 <x-traffic-amount :bytes="$limit['used']" /></span>
        @if ($limit['quota'] !== null)
            @php($percent = $limit['quota'] > 0 ? round(min(100, $limit['used'] / $limit['quota'] * 100), 1) : 100)
            <strong>{{ number_format($percent, 1) }}%</strong>
        @else
            <strong>不限流量</strong>
        @endif
    </div>
    @if ($limit['quota'] !== null)
        <progress class="usage-progress" max="100" value="{{ $percent }}" aria-label="{{ $label }}额度使用比例">{{ number_format($percent, 1) }}%</progress>
        <p class="field-hint">剩余 <x-traffic-amount :bytes="$limit['remaining']" /> / <x-traffic-amount :bytes="$limit['quota']" /></p>
    @endif
    <p class="field-hint">{{ $label }}重置：{{ $limit['resets_at']?->setTimezone($timezone)->format('Y-m-d H:i:s') ?? ($loop->first ? '已撤销' : '未开始') }}</p>
@endforeach
<p class="field-hint">每周一 00:00（{{ $timezone }}）重置周额度。@if ($summary['five_hour'] !== null)5 小时窗口从首次使用开始，到时自动恢复；两项额度均有剩余时才可使用。@endif</p>
