@extends('layouts.app')
@section('title', '管理成员')
@section('description', $member->name.' · '.$member->username)

@section('header-action')
    <div class="form-actions">
        <a class="button button-primary" href="{{ route('members.assignment.edit', $member) }}">套餐与额度</a>
        <a class="button button-secondary" href="{{ route('members.usage', $member) }}">查看权益</a>
        <a class="button button-secondary" href="{{ route('members.credentials.show', $member) }}">访问凭证</a>
        <a class="button button-secondary" href="{{ route('members.index') }}">返回成员列表</a>
    </div>
@endsection

@section('content')
    <div class="content-grid">
        <section class="panel form-panel">
            <div class="section-heading">
                <h2>账号状态</h2>
                <span @class(['badge', 'badge-active' => $member->is_active, 'badge-inactive' => ! $member->is_active])>{{ $member->is_active ? '正常' : '已停用' }}</span>
            </div>
            <dl class="detail-list">
                <div><dt>显示名称</dt><dd>{{ $member->name }}</dd></div>
                <div><dt>登录账号</dt><dd>{{ $member->username }}</dd></div>
                <div><dt>密码状态</dt><dd>{{ $member->must_change_password ? '使用初始密码' : '已自行修改' }}</dd></div>
                <div><dt>配发日期（UTC）</dt><dd class="tabular">{{ $member->created_at->format('Y-m-d') }}</dd></div>
            </dl>
            <form method="post" action="{{ route('members.status', $member) }}">
                @csrf
                @method('patch')
                <input type="hidden" name="is_active" value="{{ $member->is_active ? '0' : '1' }}">
                <button @class(['button', 'button-danger' => $member->is_active, 'button-secondary' => ! $member->is_active]) type="submit">{{ $member->is_active ? '停用账号' : '重新启用' }}</button>
            </form>
            <p class="field-hint">停用后已有登录失效。重新启用后，成员需要重新登录。</p>
        </section>
        <section class="panel form-panel">
            <h2>重置初始密码</h2>
            <p class="muted">忘记密码时，重新配发初始密码。已有登录会失效；成员可以继续使用新密码，也可以自行修改。</p>
            <form class="form-stack" method="post" action="{{ route('members.password', $member) }}">
                @csrf
                @method('put')
                <x-field name="password" label="新初始密码" type="password" autocomplete="new-password" minlength="8" maxlength="72" hint="至少 8 个字符，不超过 72 字节。点右侧眼睛可查看明文。" reveal required />
                <x-field name="password_confirmation" label="确认初始密码" type="password" autocomplete="new-password" minlength="8" maxlength="72" reveal required />
                <div class="form-actions"><button class="button button-primary" type="submit">重置密码</button></div>
            </form>
        </section>
    </div>
@endsection
