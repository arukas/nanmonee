@props(['groups', 'selected' => [], 'label' => '访问组'])
@php($selectionError = $errors->first('access_group_ids') ?: $errors->first('access_group_ids.*'))

<fieldset class="field" aria-describedby="access_group_ids-help" aria-invalid="{{ $selectionError ? 'true' : 'false' }}">
    <legend>{{ $label }}</legend>
    <input type="hidden" name="access_group_ids" value="">
    @forelse ($groups as $group)
        <label class="checkbox-label" for="access_group_{{ $group->id }}">
            <input id="access_group_{{ $group->id }}" type="checkbox" name="access_group_ids[]" value="{{ $group->id }}" @checked(in_array($group->id, (array) old('access_group_ids', $selected)))>
            <span>{{ $group->name }} <span class="muted">#{{ $group->id }}{{ $group->is_active ? '' : ' · 已停用，可保留或移除' }}</span></span>
        </label>
    @empty
        <p class="field-hint">没有可选访问组，请先到<a href="{{ route('access-groups.index') }}">访问组管理</a>创建或启用。</p>
    @endforelse
    <p id="access_group_ids-help" @class(['field-hint', 'field-error' => (bool) $selectionError])>{{ $selectionError ?: '可多选；全部不选表示不分配节点访问范围。停用组只能保留已有绑定。' }}</p>
</fieldset>
