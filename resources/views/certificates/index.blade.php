@extends('layouts.app')
@section('title', '证书管理')
@section('description', '集中维护节点 TLS 证书、自动续期与引用关系。')

@section('header-action')
    <a class="button button-primary" href="{{ route('certificates.create') }}">＋ 新建证书</a>
@endsection

@section('content')
    <section class="panel list-panel" aria-label="证书列表">
        <div class="list-toolbar"><h2>证书 <span class="count">{{ $certificates->total() }}</span></h2></div>
        <div class="table-scroll" tabindex="0" role="region" aria-label="证书表格，可横向滚动">
            <table class="table-cards">
                <thead><tr><th scope="col">名称 / 域名</th><th scope="col">来源</th><th scope="col">状态 / 到期</th><th scope="col">节点</th><th scope="col"><span class="sr-only">操作</span></th></tr></thead>
                <tbody>
                    @forelse ($certificates as $certificate)
                        @php($inspection = $certificate->inspection())
                        <tr>
                            <th scope="row"><strong class="table-name">{{ $certificate->name }}</strong><span class="muted table-secondary">{{ implode(', ', $certificate->domains) }}</span></th>
                            <td data-label="来源">
                                @if ($certificate->source === \App\Enums\CertificateSource::SelfSigned)
                                    <span class="badge badge-warning" title="自签证书存在被中间人攻击的危险">⚠ {{ $certificate->source->label() }}</span>
                                @else
                                    {{ $certificate->source->label() }}
                                @endif
                                @if ($inspection)
                                    <span class="muted table-secondary">{{ $inspection['key_algorithm'] }} · {{ $inspection['issuer_short'] }} · {{ $inspection['chain_count'] }} 级链</span>
                                @elseif ($certificate->source->autoRenews())
                                    <span class="muted table-secondary">目标 {{ $certificate->effectiveKeyAlgorithm()->label() }} · 尚未签发</span>
                                @endif
                            </td>
                            <td data-label="状态 / 到期">
                                <span @class(['badge', 'badge-active' => $certificate->usable() && $certificate->expires_at->isFuture(), 'badge-inactive' => ! $certificate->usable() || $certificate->expires_at->isPast()])>{{ $certificate->status === 'active' ? ($certificate->expires_at->isFuture() ? '有效' : '已过期') : ($certificate->status === 'pending' ? '签发中' : '签发失败') }}</span>
                                <span class="table-secondary">{{ $certificate->expires_at?->toDateTimeString() ?? '尚未签发' }} UTC · v{{ $certificate->revision }}</span>
                                @if ($certificate->last_error)<span class="field-error table-secondary">{{ $certificate->last_error }}</span>@endif
                            </td>
                            <td data-label="引用节点">{{ $certificate->nodes_count }}</td>
                            <td class="table-actions-cell"><a class="table-action" href="{{ route('certificates.edit', $certificate) }}" aria-label="编辑 {{ $certificate->name }}">管理 →</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="empty-state"><span class="empty-symbol" aria-hidden="true">＋</span><h3>还没有证书</h3><p class="muted">可上传现有证书、创建自签证书，或通过 Cloudflare DNS-01 申请。</p><a class="button button-secondary" href="{{ route('certificates.create') }}">新建第一个证书</a></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($certificates->hasPages())
            <nav class="pagination" aria-label="证书分页">
                <p class="muted">第 {{ $certificates->currentPage() }} / {{ $certificates->lastPage() }} 页 · 共 {{ $certificates->total() }} 个证书</p>
                <div>
                    @if ($certificates->previousPageUrl())<a class="button button-secondary" href="{{ $certificates->previousPageUrl() }}">上一页</a>@endif
                    @if ($certificates->nextPageUrl())<a class="button button-secondary" href="{{ $certificates->nextPageUrl() }}">下一页</a>@endif
                </div>
            </nav>
        @endif
    </section>
    <p class="page-note">自签和 DNS-01 证书在到期前 30 天进入自动续期窗口。上传证书不自动续期；私钥与 Cloudflare Token 均加密保存。</p>
@endsection
