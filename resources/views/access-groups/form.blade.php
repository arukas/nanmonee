@extends('layouts.app')
@section('title', $accessGroup->exists ? '编辑访问组' : '新建访问组')
@section('description', $accessGroup->exists ? $accessGroup->name : '为节点使用权限准备分组。')

@section('header-action')
    <a class="button button-secondary" href="{{ route('access-groups.index') }}">返回访问组列表</a>
@endsection

@section('content')
    <div class="content-grid">
        <section class="panel form-panel">
            <h2>访问组信息</h2>
            <form class="form-stack" method="post" action="{{ $accessGroup->exists ? route('access-groups.update', $accessGroup) : route('access-groups.store') }}">
                @csrf
                @if ($accessGroup->exists) @method('put') @endif
                <x-field name="name" label="访问组名称" :value="$accessGroup->name" maxlength="100" placeholder="例如：普通共享" required />
                <div class="form-actions"><button class="button button-primary" type="submit">{{ $accessGroup->exists ? '保存访问组' : '创建访问组' }}</button></div>
            </form>
        </section>
        <aside class="panel guide-panel">
            @if ($accessGroup->exists)
                <div class="section-heading">
                    <h2>访问组状态</h2>
                    <span @class(['badge', 'badge-active' => $accessGroup->is_active, 'badge-inactive' => ! $accessGroup->is_active])>{{ $accessGroup->is_active ? '已启用' : '已停用' }}</span>
                </div>
                <form class="form-stack" method="post" action="{{ route('access-groups.status', $accessGroup) }}">
                    @csrf
                    @method('patch')
                    <input type="hidden" name="is_active" value="{{ $accessGroup->is_active ? '0' : '1' }}">
                    <div class="form-actions"><button @class(['button', 'button-danger' => $accessGroup->is_active, 'button-secondary' => ! $accessGroup->is_active]) type="submit">{{ $accessGroup->is_active ? '停用访问组' : '重新启用' }}</button></div>
                </form>
            @else
                <p class="eyebrow">访问权限</p>
                <h2>用分组划分可用节点</h2>
            @endif
            <ol class="guide-steps">
                <li><strong>范围清楚</strong><span class="muted">例如普通共享与测试节点，分别建立访问组。</span></li>
                <li><strong>保留分组</strong><span class="muted">不再使用时可停用，名称、组标识和操作记录会保留，可随时重新启用。</span></li>
                <li><strong>独立分配</strong><span class="muted">套餐可配置默认组，成员可单独调整；停用组保留已有绑定，真实节点授权尚未接入。</span></li>
            </ol>
        </aside>
    </div>
@endsection
