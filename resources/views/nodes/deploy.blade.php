@extends('layouts.app')
@section('title', '部署节点')
@section('description', $node->name.' · '.$node->vps->name)

@section('header-action')
    <div class="form-actions">
        <a class="button button-secondary" href="{{ route('nodes.edit', $node) }}">编辑节点</a>
        <a class="button button-secondary" href="{{ route('vps.show', $node->vps) }}">返回 VPS 详情</a>
        <a class="button button-primary" href="{{ route('nodes.install', $node) }}">下载安装脚本</a>
    </div>
@endsection

@section('content')
    <div class="content-grid">
        <section class="panel">
            <div class="section-heading"><h2>实例信息</h2><a class="table-action" href="{{ route('nodes.install', $node) }}">下载安装脚本</a></div>
            <dl class="detail-list">
                <div><dt>节点</dt><dd>{{ $node->name }}（#{{ $node->id }}）</dd></div>
                <div><dt>VPS</dt><dd>{{ $node->vps->name }} · <span class="tabular">{{ $node->vps->public_address }}</span></dd></div>
                <div><dt>协议 / 端口</dt><dd>{{ $protocol->label() }} · <span class="tabular">{{ $node->port }}</span></dd></div>
                <div><dt>systemd 实例</dt><dd class="tabular">{{ $unit }}</dd></div>
                <div><dt>启动配置</dt><dd class="tabular">{{ $configPath }}</dd></div>
                <div><dt>状态与队列</dt><dd class="tabular">{{ $statePath }}</dd></div>
            </dl>
            <p class="page-note">安装脚本在 VPS 本机生成独立的回环控制秘密与端口，并写入 <code>{{ $configPath }}</code>；面板不保存该秘密，也不通过 SSH 操作服务器。</p>
        </section>
        <aside class="panel guide-panel">
            <h2>安装前提</h2>
            <p class="page-note">VPS 已安装固定版本的 <code>/opt/nanmonee-node/current/bin/nanmonee-node</code>，并已创建系统用户 <code>nanmonee-node</code> 与安装目录。脚本会在缺失时创建用户，但不会自动下载二进制。</p>
            <p class="page-note">实例以非 root 运行，只额外授予监听低端口所需的 <code>CAP_NET_BIND_SERVICE</code>；本机控制入口仅监听 127.0.0.1 的高端口。</p>
            <p class="page-note">同一 VPS 的每个节点使用独立配置、状态目录、队列、面板密钥和控制秘密；重启或重装一个节点不会影响其他节点。</p>
        </aside>
    </div>

    <section class="panel">
        <div class="section-heading"><h2>在 VPS 上执行</h2><a class="table-action" href="{{ route('nodes.api-config', $node) }}">下载启动配置</a></div>
        <ol class="deploy-steps">
            <li><p>下载 <a href="{{ route('nodes.install', $node) }}">node-{{ $node->id }}-install.sh</a>，上传到目标 VPS。</p></li>
            <li><p>以 root 执行；重复执行会复用同一实例、控制秘密和端口，只更新配置并重启该节点。</p>
<pre><code>scp node-{{ $node->id }}-install.sh root&#64;{{ str_contains($node->vps->public_address, ':') ? '['.$node->vps->public_address.']' : $node->vps->public_address }}:/root/
ssh root&#64;{{ $node->vps->public_address }} sh /root/node-{{ $node->id }}-install.sh</code></pre></li>
            <li><p>检查实例状态与最近日志：</p>
<pre><code>systemctl status {{ $unit }}
journalctl -u {{ $unit }} -n 30 --no-pager</code></pre></li>
            <li><p>本机控制入口只用于该实例；配置路径固定为 <code>{{ $configPath }}</code>：</p>
<pre><code>/opt/nanmonee-node/current/bin/nanmonee-nodectl -config {{ $configPath }} -op status</code></pre></li>
        </ol>
        <p class="page-note">部署完成后回到面板查看「通信状态」。通信在线只表示面板收到有效请求，不代表内核或代理已可用；真实连接验收在 N1-4 统一执行。</p>
    </section>
@endsection
