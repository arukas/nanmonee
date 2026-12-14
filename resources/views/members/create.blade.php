@extends('layouts.app')
@php($context = \App\View\Components\MemberNavigation::context(request()))
@section('title', '配发账号')
@section('description', '为新成员设置账号与初始密码。')

@section('header-action')
    <a class="button button-secondary" href="{{ route('members.index', $context) }}">返回成员列表</a>
@endsection

@section('content')
    <div class="content-grid">
        <section class="panel form-panel">
            <h2>成员信息</h2>
            <form class="form-stack" method="post" action="{{ route('members.store', $context) }}">
                @csrf
                <x-field name="name" label="显示名称" maxlength="50" placeholder="例如：小林" required />
                <x-field name="username" label="登录账号" autocomplete="off" minlength="3" maxlength="32" pattern="[a-z0-9][a-z0-9_.\-]{2,31}" hint="3–32 位小写字母、数字、点、下划线或短横线，以字母或数字开头。" placeholder="例如：xiaolin" required />
                <x-field name="password" label="初始密码" type="password" autocomplete="new-password" minlength="8" maxlength="72" hint="至少 8 个字符，不超过 72 字节。点右侧眼睛可查看明文。" reveal required />
                <x-field name="password_confirmation" label="确认初始密码" type="password" autocomplete="new-password" minlength="8" maxlength="72" reveal required />
                <div class="form-actions"><button class="button button-primary" type="submit">配发账号</button></div>
            </form>
        </section>
        <aside class="panel guide-panel">
            <p class="eyebrow">配发之后</p>
            <h2>让成员自己保管密码</h2>
            <ol class="guide-steps">
                <li><strong>交付账号</strong><span class="muted">把登录地址、账号和初始密码交给成员。</span></li>
                <li><strong>自行改密</strong><span class="muted">成员可以继续使用初始密码，也可以随时修改。</span></li>
                <li><strong>随时管理</strong><span class="muted">需要时可停用账号，或重新配发初始密码。</span></li>
            </ol>
            <p class="muted">初始密码不会在保存后显示，也不会通过邮件发送。</p>
        </aside>
    </div>
@endsection
