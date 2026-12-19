@props(['node'])
@php($recent = $node->hasRecentCommunication())
<div>
    <span @class(['badge', 'badge-active' => $recent, 'badge-inactive' => ! $recent])>{{ $node->last_seen_at ? ($recent ? '在线（通信）' : '离线（超时）') : '未通信' }}</span>
    <p class="field-hint">
        @if ($node->last_seen_at)
            最后通信（UTC）：<time datetime="{{ $node->last_seen_at->toIso8601String() }}">{{ $node->last_seen_at->format('Y-m-d H:i:s') }}</time>@if ($node->last_seen_ip) · 来源 <span class="tabular">{{ $node->last_seen_ip }}</span>@endif
        @else
            尚未收到有效通信
        @endif
    </p>
</div>
