@extends('layouts.app')
@php($context = \App\View\Components\MemberNavigation::context(request()))
@section('title', '管理成员')
@section('description', $member->name.' · '.$member->username)

@section('content')
    <x-member-navigation :member="$member" />
    @include('members.overview')
    <div class="content-grid content-grid-equal member-account">
        <section class="panel form-panel">
            <div class="section-heading">
                <h2>账号状态</h2>
                <span @class(['badge', 'badge-active' => $member->is_active, 'badge-inactive' => ! $member->is_active])>{{ $member->is_active ? '正常' : '已停用' }}</span>
            </div>
            <dl class="detail-list">
                <div><dt>密码状态</dt><dd>{{ $member->must_change_password ? '使用初始密码' : '已自行修改' }}</dd></div>
                <div><dt>配发日期（UTC）</dt><dd class="tabular">{{ $member->created_at->format('Y-m-d') }}</dd></div>
            </dl>
            <details class="member-sensitive">
                <summary>{{ $member->is_active ? '停用账号' : '重新启用' }}</summary>
                <p class="field-hint">停用后已有登录失效。重新启用后，成员需要重新登录。</p>
                <form method="post" action="{{ route('members.status', ['member' => $member, ...$context]) }}">
                    @csrf
                    @method('patch')
                    <input type="hidden" name="is_active" value="{{ $member->is_active ? '0' : '1' }}">
                    <button @class(['button', 'button-danger' => $member->is_active, 'button-secondary' => ! $member->is_active]) type="submit">{{ $member->is_active ? '确认停用账号' : '确认重新启用' }}</button>
                </form>
            </details>
        </section>
        <details class="panel form-panel member-sensitive" @if ($errors->hasAny(['password', 'password_confirmation'])) open @endif>
            <summary>重置初始密码</summary>
            <p class="muted">忘记密码时，重新配发初始密码。已有登录会失效；成员可以继续使用新密码，也可以自行修改。</p>
            <form class="form-stack" method="post" action="{{ route('members.password', ['member' => $member, ...$context]) }}">
                @csrf
                @method('put')
                <x-field name="password" label="新初始密码" type="password" autocomplete="new-password" minlength="8" maxlength="72" hint="至少 8 个字符，不超过 72 字节。点右侧眼睛可查看明文。" reveal required />
                <x-field name="password_confirmation" label="确认初始密码" type="password" autocomplete="new-password" minlength="8" maxlength="72" reveal required />
                <div class="form-actions"><button class="button button-primary" type="submit">重置密码</button></div>
            </form>
        </details>
    </div>
@endsection
