@props(['groups'])

@forelse ($groups as $group)
    <span class="block">{{ $group->name }}{{ $group->is_active ? '' : '（已停用）' }}</span>
@empty
    未配置访问组
@endforelse
