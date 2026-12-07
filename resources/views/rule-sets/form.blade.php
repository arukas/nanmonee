@extends('layouts.app')
@section('title', $set->exists ? '编辑规则集' : '新建规则集')

@section('header-action')
    <a class="button button-secondary" href="{{ route('rule-sets.index') }}">返回规则集管理</a>
@endsection

@section('content')
    <section class="panel form-panel" aria-label="规则集配置">
        <form class="form-stack" method="post" action="{{ $set->exists ? route('rule-sets.update', $set) : route('rule-sets.store') }}">
            @csrf
            @if ($set->exists) @method('put') @endif
            @error('rule_set') <p class="field-error" role="alert">{{ $message }}</p> @enderror
            <x-field name="tag" label="标签" :value="$set->tag" maxlength="64" placeholder="geosite-telegram" required />
            <x-field name="url" label="远程二进制规则集地址" type="url" :value="$set->url" maxlength="1024" placeholder="https://fastly.jsdelivr.net/gh/SagerNet/sing-geosite@rule-set/geosite-telegram.srs" required />
            <input type="hidden" name="is_active" value="0">
            <label class="checkbox-label"><input type="checkbox" name="is_active" value="1" @checked(old('is_active', $set->is_active))> 启用规则集</label>
            @error('is_active') <p class="field-error">{{ $message }}</p> @enderror
            <div class="form-actions"><button class="button button-primary" type="submit">保存规则集</button></div>
        </form>
        @if ($set->exists)
            <form method="post" action="{{ route('rule-sets.destroy', $set) }}">
                @csrf
                @method('delete')
                <button class="button button-danger" type="submit">删除规则集</button>
            </form>
        @endif
    </section>
@endsection
