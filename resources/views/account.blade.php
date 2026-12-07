@extends('layouts.app')
@section('title', '我的账号')
@section('description', '查看你的账号信息与登录状态。')

@section('content')
    <section class="panel form-panel">
        <div class="section-heading"><h2>账号信息</h2><span class="badge badge-active">正常</span></div>
        <dl class="detail-list">
            <div><dt>显示名称</dt><dd>{{ auth()->user()->name }}</dd></div>
            <div><dt>登录账号</dt><dd>{{ auth()->user()->username }}</dd></div>
            <div><dt>账号身份</dt><dd>{{ auth()->user()->is_admin ? '管理员' : '成员' }}</dd></div>
        </dl>
        <a class="button button-secondary" href="{{ route('password.edit') }}">修改密码</a>
    </section>
@endsection
