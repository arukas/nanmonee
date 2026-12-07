@extends('layouts.app')
@section('title', '修改密码')
@section('description', '设置你自己的密码，修改后其他设备需要重新登录。')

@section('content')
    <section class="panel form-panel">
        @if (auth()->user()->must_change_password)
            <div class="notice">你正在使用管理员配发的初始密码。可以现在设置自己的密码，也可以继续使用。</div>
        @endif
        <form class="form-stack" method="post" action="{{ route('password.update') }}">
            @csrf
            @method('put')
            @isset($mcpCall)
                <input type="hidden" name="mcp_call" value="{{ $mcpCall }}">
                <p class="field-hint">保存后将完成此 MCP 改密请求。</p>
            @endisset
            <x-field name="current_password" label="当前密码" type="password" autocomplete="current-password" maxlength="72" reveal required />
            <x-field name="password" label="新密码" type="password" autocomplete="new-password" minlength="8" maxlength="72" hint="至少 8 个字符，不超过 72 字节；可以使用空格。点右侧眼睛可查看明文。" reveal required />
            <x-field name="password_confirmation" label="确认新密码" type="password" autocomplete="new-password" minlength="8" maxlength="72" reveal required />
            <div class="form-actions">
                <button class="button button-primary" type="submit">保存新密码</button>
                <a class="button button-secondary" href="{{ route('home') }}">{{ auth()->user()->must_change_password ? '暂不修改' : '取消' }}</a>
            </div>
        </form>
    </section>
@endsection
