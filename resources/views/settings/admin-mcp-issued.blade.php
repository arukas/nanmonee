@extends('layouts.app')
@section('title', 'MCP Token 已签发')
@section('description', '此页仅在签发成功时显示 Token。请立即存入客户端的凭证配置。')

@section('content')
    <section class="panel form-panel">
        <h2>{{ $token->name }}</h2>
        <div class="form-stack">
            <div class="field">
                <label for="mcp-endpoint">服务地址</label>
                <input id="mcp-endpoint" value="{{ $endpoint }}" readonly>
                <button class="button button-secondary" type="button" data-copy-value="mcp-endpoint">复制地址</button>
            </div>
            <div class="field">
                <label for="mcp-token">Token</label>
                <input id="mcp-token" value="{{ $plain }}" readonly autocomplete="off" spellcheck="false">
                <button class="button button-primary" type="button" data-copy-value="mcp-token">复制 Token</button>
            </div>
            <div class="field">
                <label for="mcp-codex-config">Codex 配置示例</label>
                <textarea id="mcp-codex-config" class="mcp-client-config" rows="3" readonly>[mcp_servers.nanmonee]
url = "{{ $endpoint }}"
bearer_token_env_var = "NANMONEE_MCP_TOKEN"</textarea>
                <p class="field-hint">把 Token 存入客户端启动环境的 NANMONEE_MCP_TOKEN。导出敏感内容前，请核对客户端的留存设置。</p>
                <button class="button button-secondary" type="button" data-copy-value="mcp-codex-config">复制配置</button>
            </div>
            <p class="field-hint" data-copy-status role="status"></p>
            <div class="form-actions"><a class="button button-secondary" href="{{ route('settings.mcp.index') }}">返回 Token 列表</a></div>
        </div>
    </section>
@endsection
