@extends('layouts.app')
@section('title', '登录')

@section('content')
    <p class="eyebrow">欢迎回来</p>
    <h2>登录你的空间</h2>
    <p class="muted">使用管理员配发的账号和密码。</p>
    <form class="form-stack" method="post" action="{{ route('login') }}">
        @csrf
        <x-field name="username" label="账号" autocomplete="username" maxlength="32" placeholder="你的账号" required autofocus />
        <x-field name="password" label="密码" type="password" autocomplete="current-password" maxlength="72" placeholder="输入密码" required />
        <button class="button button-primary button-full" type="submit">登录</button>
    </form>
    <p class="login-note">没有账号或忘记密码？请联系管理员。</p>
@endsection
