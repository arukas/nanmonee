@php
    $sections = [
        'members.edit' => '成员概览',
        'members.assignment.edit' => '管理套餐与额度',
        'members.usage' => '权益与用量',
        'members.credentials.show' => '访问凭证',
    ];
    $current = request()->routeIs('members.credentials.tokens') ? 'members.credentials.show' : request()->route()->getName();
@endphp
<nav class="member-navigation" aria-label="成员管理导航">
    <a class="button button-secondary" href="{{ route('members.index', $context) }}">← 返回成员列表</a>
    @foreach ($sections as $route => $label)
        <a class="button button-secondary" href="{{ route($route, ['member' => $member, ...$context]) }}"
            @if ($current === $route) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
</nav>
