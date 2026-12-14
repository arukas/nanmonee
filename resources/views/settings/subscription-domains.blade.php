@extends('layouts.app')
@section('title', '订阅域名')
@section('description', '为通用订阅和加密订阅提供备用地址。成员可以在「我的订阅」切换域名。')

@section('content')
    <div class="content-grid">
        <section class="panel form-panel">
            <div class="section-heading"><h2>备用域名</h2><span class="badge">已配置 {{ count($setting->subscription_domains ?? []) }} 个</span></div>
            <p class="field-hint">主站为 <bdi>{{ $primary }}</bdi>，始终可选。</p>
            <form class="form-stack" method="post" action="{{ route('settings.subscription-domains.update') }}">
                @csrf
                @method('put')
                <div class="field">
                    <label for="domains">每行一个域名</label>
                    <textarea id="domains" name="domains" rows="5" maxlength="4096" spellcheck="false" autocapitalize="none" placeholder="sub.example.com" aria-invalid="{{ $errors->has('domains') ? 'true' : 'false' }}" aria-describedby="domains-help">{{ is_string(old('domains')) ? old('domains') : ($errors->any() ? '' : implode("\n", $setting->subscription_domains ?? [])) }}</textarea>
                    <p id="domains-help" @class(['field-hint', 'field-error' => $errors->has('domains')])>{{ $errors->first('domains') ?: '使用 HTTPS，端口为 443。留空保存可移除所有备用选项。' }}</p>
                </div>
                <input type="hidden" name="prefer_backup" value="0">
                <label class="checkbox-label"><input type="checkbox" name="prefer_backup" value="1" @checked(old('prefer_backup', $setting->prefer_subscription_domain))>默认使用第一个备用域名生成订阅链接</label>
                <div class="form-actions"><button class="button button-primary" type="submit">保存订阅域名</button></div>
            </form>
        </section>
        <aside class="panel guide-panel">
            <h2>启用前检查</h2>
            <ol class="guide-steps">
                <li><strong>确认域名归属</strong><span class="muted">客户端会把个人订阅令牌发送到所选域名。只填写由你控制的域名。</span></li>
                <li><strong>先接入 HTTPS</strong><span class="muted">配置 DNS、证书和反向代理，将 /api/subscriptions 及其子路径转给本面板，关闭缓存并隐藏日志中的令牌。此处只设置链接地址。</span></li>
                <li><strong>更新已导入的链接</strong><span class="muted">移除域名不会停用原地址或撤销令牌。下线域名前，通知成员更换地址并确认旧令牌已失效。</span></li>
            </ol>
        </aside>
    </div>
@endsection
