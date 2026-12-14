@extends('layouts.app')
@php($context = \App\View\Components\MemberNavigation::context(request()))
@section('title', '成员访问凭证')
@section('description', $member->name.' · '.$member->username)

@section('content')
    <x-member-navigation :member="$member" />
    <a class="button button-secondary member-related" href="{{ route('operations.subscriptions', ['member' => $member->id]) }}" target="_blank" rel="noopener noreferrer">订阅请求（新标签页）</a>
    @if (! $credential)
        <section class="panel form-panel">
            <h2>尚未生成访问凭证</h2>
            <p class="muted">为该成员生成独立的连接 UUID 和订阅令牌。生成凭证不会授予套餐或节点使用权限。</p>
            <form method="post" action="{{ route('members.credentials.store', ['member' => $member, ...$context]) }}">
                @csrf
                <button class="button button-primary" type="submit">生成访问凭证</button>
            </form>
        </section>
    @else
        <section class="panel form-panel" aria-label="访问凭证">
            <div class="section-heading"><h2>访问凭证</h2><span class="badge badge-active">已生成</span></div>
            <dl class="detail-list">
                @foreach (['subscription' => '订阅令牌', 'connection' => '连接凭证'] as $kind => $label)
                    <div><dt>{{ $label }}</dt><dd class="tabular">版本 {{ $credential->{$kind.'_version'} }} · {{ $credential->{$kind.'_rotated_at'}->format('Y-m-d H:i:s') }} UTC</dd></div>
                @endforeach
            </dl>
            @isset($subscriptionToken)
                <x-field name="current_token" label="当前订阅令牌" :value="$subscriptionToken" readonly autocomplete="off" spellcheck="false" />
                <a class="button button-secondary" href="{{ route('members.credentials.show', ['member' => $member, ...$context]) }}">隐藏订阅令牌</a>
            @else
                <form method="post" action="{{ route('members.credentials.tokens', ['member' => $member, ...$context]) }}">
                    @csrf
                    <button class="button button-secondary" type="submit">查看订阅令牌</button>
                </form>
                @include('members.credential-reset-form', ['action' => route('members.credentials.reset', ['member' => $member, ...$context])])
            @endisset
        </section>
    @endif
    <p class="page-note">凭证加密保存。连接 UUID 变更由节点默认每 60 秒拉取；同步后拒绝旧 UUID 并关闭其既有 TCP/UDP 连接，成员需更新客户端配置。通信故障会延迟生效。成员可在「我的订阅」获取对应客户端的链接。</p>
@endsection
