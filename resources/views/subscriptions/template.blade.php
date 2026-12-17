@extends('layouts.app')
@section('title', $global ? '全站订阅模板' : '我的订阅模板')
@section('description', $global ? '为每种客户端设置全站默认配置。使用全站默认的成员在下次获取完整配置时收到更新。' : '按客户端编辑 DNS、策略和规则。保存后用通用订阅链接刷新 Mihomo 或 sing-box。小火箭请在「配置」中更新。Quantumult X 仅刷新节点，请从「手动下载配置」下载完整配置后导入。')

@section('header-action')
    @unless ($global)
        <a class="button button-secondary" href="{{ route('subscription.show') }}#subscription-link">返回我的订阅</a>
    @endunless
@endsection

@section('content')
    @php($routes = $global ? 'settings.subscription-templates' : 'subscription.templates')
    <section class="panel" aria-labelledby="template-title">
        <nav class="form-actions" aria-label="选择客户端">
            @foreach (\App\Subscriptions\SubscriptionFormat::templateCases() as $client)
                <a @class(['button', 'button-primary' => $client === $format, 'button-secondary' => $client !== $format]) href="{{ route($routes.'.edit', $client->value) }}" @if ($client === $format) aria-current="page" @endif>{{ $client->label() }}</a>
            @endforeach
        </nav>
        <div class="section-heading usage-description">
            <h2 id="template-title">{{ $format->label() }} 配置模板</h2>
            <span class="muted">{{ $override !== null ? ($global ? '全站自定义' : '个人模板') : ($global ? '内置默认' : '全站默认') }}</span>
        </div>
        <form id="subscription-template-form" method="post" action="{{ route($routes.'.save', $format->value) }}" class="form-stack">
            @csrf
            @method('put')
            <div class="field">
                <label for="template-body" id="template-body-label">模板内容</label>
                <p id="template-hint" class="field-hint">
                    @switch($format->value)
                        @case('shadowrocket')
                            小火箭使用带节点的 Clash YAML。保留 <code>proxies: @{{nodes}}</code> 和策略组内的 <code>[@{{node_names}}]</code>，最后用 <code>MATCH,PROXY</code> 指定默认策略。
                            @break
                        @case('mihomo')
                            保留顶层 <code>proxies: @{{nodes}}</code>。策略组可用 <code>[@{{node_names}}]</code> 引用节点名称，规则集地址可用 <code>@{{origin}}</code> 引用当前订阅域名。
                            @break
                        @case('sing-box')
                            在 <code>outbounds</code> 数组内保留 <code>@{{nodes}}</code>。选择器可用 <code>[@{{node_names}}]</code> 引用节点名称。
                            @break
                        @case('qx')
                            在 <code>[server_local]</code> 中单独一行保留 <code>@{{nodes}}</code>。策略组可用 <code>@{{node_names}}</code> 引用节点名称。
                            @break
                    @endswitch
                </p>
                <textarea id="template-body" name="body" class="subscription-template" rows="16" required spellcheck="false" autocomplete="off" autocapitalize="off" aria-invalid="{{ $errors->has('body') ? 'true' : 'false' }}" aria-describedby="template-hint" @if ($format->extension() === 'yaml') data-template-source data-editor-language="yaml" @endif>{{ is_string(old('body')) ? old('body') : $body }}</textarea>
                @if ($format->extension() === 'yaml')
                    <input type="hidden" name="body" data-template-value disabled>
                    <div class="template-code-editor" data-template-editor hidden>
                        <div data-template-editor-mount></div>
                        <div class="template-editor-meta" id="template-editor-status"><span class="accent">YAML</span><span>Tab 缩进 · Shift+Tab 减少缩进 · Ctrl/Cmd+F 搜索</span></div>
                    </div>
                @endif
            </div>
        </form>
        <div class="form-actions usage-description">
            <button class="button button-primary" type="submit" form="subscription-template-form">{{ $global ? '保存全站默认' : '保存个人模板' }}</button>
            @if ($override !== null)
                <form method="post" action="{{ route($routes.'.reset', $format->value) }}">
                    @csrf
                    @method('delete')
                    <button class="button button-secondary" type="submit">{{ $global ? '恢复内置默认' : '恢复全站默认' }}</button>
                </form>
            @endif
        </div>
    </section>
@endsection
