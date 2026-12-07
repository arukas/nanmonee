@extends('layouts.app')
@section('title', 'VPS 全局出站规则')
@section('description', '规则适用于所有 VPS 上受管 sing-box 节点的代理流量。')

@section('header-action')
    <a class="button button-secondary" href="{{ route('vps.index') }}">返回 VPS 管理</a>
@endsection

@section('content')
    <section class="panel form-panel" aria-label="全局出站规则">
        <form class="form-stack" method="post" action="{{ route('vps.outbound-rules.update') }}">
            @csrf
            @method('put')
            @include('nodes.outbound-rules-field', ['label' => '全局规则（JSON）', 'example' => '[{"port": 25, "action": "reject"}, {"protocol": ["bittorrent"], "action": "reject"}]'])
            <p class="field-hint">先将所有节点升级至兼容的 Agent 版本（基础规则 0.12.0+、ip_cidr 0.13.0+、network/keyword/regex 0.16.0+、protocol 嗅探 0.17.0+）。同步时节点会重载内核并断开已有代理连接。有规则时旧版 Agent 会暂停代理。</p>
            <div class="form-actions"><button class="button button-primary" type="submit">保存全局出站规则</button></div>
        </form>
    </section>
@endsection
