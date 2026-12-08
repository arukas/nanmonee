@extends('layouts.app')
@section('title', 'MCP 接入')
@section('description', '为每个客户端签发独立 Token，并按需撤销。')

@section('content')
    <section class="panel form-panel">
        <h2>签发 Token</h2>
        <form class="form-stack" method="post" action="{{ route('settings.mcp.store') }}">
            @csrf
            <div class="field">
                <label for="mcp-name">用途名称</label>
                <input id="mcp-name" name="name" value="{{ old('name') }}" maxlength="80" required @error('name') aria-invalid="true" aria-describedby="mcp-name-error" @enderror>
                @error('name') <p class="field-error" id="mcp-name-error">{{ $message }}</p> @enderror
            </div>
            <div class="field">
                <label for="mcp-days">有效期</label>
                <select id="mcp-days" name="days" required @error('days') aria-invalid="true" aria-describedby="mcp-days-error" @enderror>
                    @foreach (\App\Models\AdminMcpToken::LIFETIMES as $days)
                        <option value="{{ $days }}" @selected((int) old('days', 30) === $days)>{{ $days }} 天</option>
                    @endforeach
                </select>
                @error('days') <p class="field-error" id="mcp-days-error">{{ $message }}</p> @enderror
            </div>
            <fieldset class="field">
                <legend>授权范围</legend>
                <label class="checkbox-label"><input type="checkbox" checked disabled><span>查询 · 查看后台业务状态和本人调用结果</span></label>
                @foreach ([
                    \App\Models\AdminMcpToken::MANAGE => '执行日常管理操作，包括清零和轮换凭证',
                    \App\Models\AdminMcpToken::SENSITIVE => '导出订阅令牌或部署附件，内容可能被客户端留存',
                    \App\Models\AdminMcpToken::OPERATIONS => '管理发布物、升级与重试任务，同时需要管理权限',
                ] as $scope => $effect)
                    <label class="checkbox-label">
                        <input type="checkbox" name="scopes[]" value="{{ $scope }}" @checked(in_array($scope, (array) old('scopes', []), true))>
                        <span>{{ \App\Models\AdminMcpToken::SCOPES[$scope] }} · {{ $effect }}</span>
                    </label>
                @endforeach
                @error('scopes') <p class="field-error" role="alert">{{ $message }}</p> @enderror
                @error('scopes.*') <p class="field-error" role="alert">{{ $message }}</p> @enderror
            </fieldset>
            <div class="form-actions"><button class="button button-primary" type="submit">签发 Token</button></div>
        </form>
    </section>

    <section class="panel">
        <div class="section-heading"><h2>我的 Token</h2></div>
        <p class="field-hint">剩余不足 3 天可续期。有效 Token 从原到期时间顺延，已过期的从续期时起算。</p>
        @error('renew_days') <p class="field-error" role="alert">{{ $message }}</p> @enderror
        @error('expected_expiry') <p class="field-error" role="alert">请刷新后重试。</p> @enderror
        <div class="table-scroll">
            <table class="table-cards">
                <thead>
                    <tr><th scope="col">名称及前缀</th><th scope="col">权限</th><th scope="col">到期（UTC）</th><th scope="col">最近使用（UTC）</th><th scope="col">撤销（UTC）</th><th scope="col">操作</th></tr>
                </thead>
                <tbody>
                    @forelse ($tokens as $token)
                        <tr>
                            <th scope="row">
                                <span class="table-name" title="{{ $token->name }}">{{ $token->name }}</span>
                                <code class="muted">{{ $token->prefix }}…</code>
                            </th>
                            <td data-label="权限"><span class="table-cell-value">{{ implode('、', array_intersect_key(\App\Models\AdminMcpToken::SCOPES, array_flip($token->scopes))) }}</span></td>
                            <td data-label="到期（UTC）"><span class="table-cell-value">{{ $token->expires_at->utc()->format('Y-m-d H:i') }}</span></td>
                            <td data-label="最近使用（UTC）"><span class="table-cell-value">{{ $token->last_used_at?->utc()->format('Y-m-d H:i') ?? '未使用' }}</span></td>
                            <td data-label="撤销（UTC）"><span class="table-cell-value">{{ $token->revoked_at?->utc()->format('Y-m-d H:i') ?? '—' }}</span></td>
                            <td data-label="操作">
                                @if ($token->canRenew(auth()->user()))
                                    <form method="post" class="form-actions" action="{{ route('settings.mcp.renew', $token->id) }}">
                                        @csrf
                                        @method('patch')
                                        <input type="hidden" name="expected_expiry" value="{{ $token->expires_at->timestamp }}">
                                        <select name="renew_days" aria-label="{{ $token->name }} 续期天数">
                                            @foreach (\App\Models\AdminMcpToken::LIFETIMES as $days)
                                                <option value="{{ $days }}" @selected($days === 30)>{{ $days }} 天</option>
                                            @endforeach
                                        </select>
                                        <button class="button button-secondary" type="submit" aria-label="续期 {{ $token->name }}">续期</button>
                                    </form>
                                @endif
                                @if ($token->revoked_at === null)
                                    <form method="post" action="{{ route('settings.mcp.destroy', $token->id) }}">
                                        @csrf
                                        @method('delete')
                                        <button class="button button-secondary" type="submit" aria-label="撤销 {{ $token->name }}">撤销</button>
                                    </form>
                                @else
                                    <span class="muted">已撤销</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="empty-state">尚未签发 Token。</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($tokens->hasPages())
            <nav class="pagination" aria-label="Token 分页">
                <span>第 {{ $tokens->currentPage() }} / {{ $tokens->lastPage() }} 页</span>
                <div>
                    @if ($tokens->previousPageUrl())<a class="button button-secondary" href="{{ $tokens->previousPageUrl() }}">上一页</a>@endif
                    @if ($tokens->nextPageUrl())<a class="button button-secondary" href="{{ $tokens->nextPageUrl() }}">下一页</a>@endif
                </div>
            </nav>
        @endif
    </section>
@endsection
