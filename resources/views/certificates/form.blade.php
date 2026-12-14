@extends('layouts.app')
@section('title', $certificate->exists ? '管理证书' : '新建证书')
@section('description', $certificate->exists ? $certificate->name : '上传、自签或通过 Cloudflare DNS-01 申请节点证书。')

@php($selectedSource = old('source', $certificate->source?->value ?? 'upload'))
@php($selectedKeyAlgorithm = old('key_algorithm', $certificate->key_algorithm?->value ?? \App\Enums\CertificateKeyAlgorithm::default()->value))
@php($inspection = $certificate->exists ? $certificate->inspection() : null)

@section('header-action')
    <a class="button button-secondary" href="{{ route('certificates.index') }}">返回证书列表</a>
@endsection

@section('content')
    <div class="content-grid">
        <section class="panel form-panel">
            <h2 id="certificate-form-title">证书配置</h2>
            @error('certificate')<p class="field-error" role="alert">{{ $message }}</p>@enderror
            <form class="form-stack" method="post" enctype="multipart/form-data" action="{{ $certificate->exists ? route('certificates.update', $certificate) : route('certificates.store') }}" aria-labelledby="certificate-form-title">
                @csrf
                @if ($certificate->exists) @method('put') @endif
                <x-field name="name" label="证书名称" :value="$certificate->name" maxlength="100" required />
                <div class="field">
                    <label for="source">证书来源</label>
                    @if ($certificate->exists)<input type="hidden" name="source" value="{{ $certificate->source->value }}">@endif
                    <select id="source" name="source" required aria-invalid="{{ $errors->has('source') ? 'true' : 'false' }}" aria-describedby="source-help" @if ($certificate->exists) disabled @endif>
                        @foreach (\App\Enums\CertificateSource::cases() as $source)
                            @php($isSelfSigned = $source === \App\Enums\CertificateSource::SelfSigned)
                            <option value="{{ $source->value }}" @if ($isSelfSigned) data-self-signed="1" @endif @selected($selectedSource === $source->value)>@if ($isSelfSigned)⚠ @endif{{ $source->label() }}</option>
                        @endforeach
                    </select>
                    <p id="source-help" @class(['field-hint', 'field-error' => $errors->has('source')])>{{ $errors->first('source') ?: '来源创建后不可更换；上传证书只替换材料，不自动续期。' }}</p>
                </div>

                <fieldset class="form-stack" data-certificate-source="self_signed dns_01" @if ($selectedSource === 'upload') hidden disabled @endif>
                    <legend>证书域名与加密格式</legend>
                    <div class="field">
                        <label for="domains">DNS SAN 域名（每行或用逗号分隔）</label>
                        <textarea id="domains" name="domains" rows="4" maxlength="4096" required aria-invalid="{{ $errors->has('domains') ? 'true' : 'false' }}" aria-describedby="domains-help" autocapitalize="none" spellcheck="false" @if ($certificate->exists) readonly @endif>{{ old('domains', $certificate->exists ? implode("\n", $certificate->domains ?? []) : '') }}</textarea>
                        <p id="domains-help" @class(['field-hint', 'field-error' => $errors->has('domains')])>{{ $errors->first('domains') ?: '支持 ASCII 域名和左侧单标签通配符，例如 example.com 与 *.example.com。' }}</p>
                    </div>
                    <div class="field">
                        <label for="key_algorithm">加密格式（密钥算法）</label>
                        <select id="key_algorithm" name="key_algorithm" required aria-invalid="{{ $errors->has('key_algorithm') ? 'true' : 'false' }}" aria-describedby="key-algorithm-help">
                            @foreach (\App\Enums\CertificateKeyAlgorithm::cases() as $algorithm)
                                <option value="{{ $algorithm->value }}" @selected($selectedKeyAlgorithm === $algorithm->value)>{{ $algorithm->label() }}</option>
                            @endforeach
                        </select>
                        <p id="key-algorithm-help" @class(['field-hint', 'field-error' => $errors->has('key_algorithm')])>{{ $errors->first('key_algorithm') ?: ($certificate->exists ? '修改后不会立即重签；点击右侧「立即续期并下发」或进入续期窗口时按新算法签发。' : '默认使用 ECDSA P-384；也可选 RSA 密钥。') }}</p>
                    </div>
                </fieldset>

                <fieldset class="form-stack" data-certificate-source="upload" @if ($selectedSource !== 'upload') hidden disabled @endif>
                    <legend>上传证书材料</legend>
                    <p class="field-hint">可选择 PEM 文件，或在下方粘贴内容；同时提供时优先读取文件。编辑时留空表示保留现有材料。</p>
                    <div class="field"><label for="certificate_file">证书链文件（fullchain.pem）</label><input id="certificate_file" name="certificate_file" type="file" aria-invalid="{{ $errors->has('certificate_file') ? 'true' : 'false' }}"></div>
                    <div class="field"><label for="private_key_file">私钥文件（privkey.pem）</label><input id="private_key_file" name="private_key_file" type="file" aria-invalid="{{ $errors->has('private_key_file') ? 'true' : 'false' }}"></div>
                    <div class="field">
                        <label for="certificate_pem">或粘贴证书链 PEM</label>
                        <textarea id="certificate_pem" name="certificate_pem" rows="8" maxlength="262144" aria-invalid="{{ $errors->has('certificate_pem') ? 'true' : 'false' }}" aria-describedby="certificate-pem-help" autocomplete="off" autocapitalize="none" spellcheck="false"></textarea>
                        <p id="certificate-pem-help" @class(['field-hint', 'field-error' => $errors->has('certificate_pem')])>{{ $errors->first('certificate_pem') ?: '从 leaf 证书读取 SAN 与有效期，并验证私钥匹配；证书内容不会回填。' }}</p>
                    </div>
                    <div class="field">
                        <label for="private_key_pem">或粘贴私钥 PEM</label>
                        <textarea id="private_key_pem" name="private_key_pem" rows="8" maxlength="65536" aria-invalid="{{ $errors->has('private_key_pem') ? 'true' : 'false' }}" aria-describedby="private-key-help" autocomplete="off" autocapitalize="none" spellcheck="false"></textarea>
                        <p id="private-key-help" @class(['field-hint', 'field-error' => $errors->has('private_key_pem')])>{{ $errors->first('private_key_pem') ?: '仅支持未加密私钥；加密保存且永不在编辑页回显。' }}</p>
                    </div>
                </fieldset>

                <fieldset class="form-stack" data-certificate-source="self_signed" @if ($selectedSource !== 'self_signed') hidden disabled @endif>
                    <legend>自签安全告警</legend>
                    <div class="feedback feedback-warning self-signed-alert" role="alert">
                        <x-icon name="warning" class="self-signed-alert-icon" />
                        <div>
                            <strong>安全告警：自签证书存在被中间人攻击（MITM）的危险</strong>
                            <p>按所选加密格式生成自签私钥（默认 ECDSA P-384），有效期 365 天，到期前自动轮换。自签证书不受公共客户端信任，订阅（Mihomo、sing-box、Quantumult X、v2rayN、Shadowrocket）会对引用节点启用跳过证书校验，不能防止主动中间人攻击。</p>
                        </div>
                    </div>
                </fieldset>

                <fieldset class="form-stack" data-certificate-source="dns_01" @if ($selectedSource !== 'dns_01') hidden disabled @endif>
                    <legend>Cloudflare DNS-01</legend>
                    <p class="field-hint">通过 Let’s Encrypt ACME v2 签发。Token 只需指定 Zone 的 DNS Write 权限；TXT 挑战记录在验证后自动删除。</p>
                    <x-field name="cloudflare_zone_id" label="Cloudflare Zone ID" :value="$certificate->cloudflare_zone_id" minlength="32" maxlength="32" pattern="[0-9a-fA-F]+" autocomplete="off" autocapitalize="none" spellcheck="false" hint="32 位 Zone ID；请确认所有域名属于该 Zone。" required />
                    <x-field name="cloudflare_token" label="Cloudflare API Token{{ $certificate->exists ? '（留空保持不变）' : '' }}" type="password" maxlength="255" autocomplete="off" hint="创建时必填。Token 加密保存，不在页面回显。" :required="! $certificate->exists" />
                </fieldset>

                <div class="form-actions"><button class="button button-primary" type="submit">{{ $certificate->exists ? '保存证书配置' : '创建证书' }}</button></div>
            </form>
        </section>

        <aside class="panel guide-panel">
            @if ($certificate->exists)
                <div class="section-heading"><h2>签发状态</h2><span @class(['badge', 'badge-active' => $certificate->usable() && $certificate->expires_at->isFuture(), 'badge-inactive' => ! $certificate->usable() || $certificate->expires_at->isPast()])>{{ $certificate->status === 'active' ? ($certificate->expires_at->isFuture() ? '有效' : '已过期') : ($certificate->status === 'pending' ? '签发中' : '签发失败') }}</span></div>
                <dl class="detail-list">
                    <div><dt>域名</dt><dd>{{ implode(', ', $certificate->domains) }}</dd></div>
                    <div>
                        <dt>加密格式</dt>
                        <dd>
                            @if ($inspection)
                                {{ $inspection['key_algorithm'] }}
                                @if ($certificate->source->autoRenews() && $inspection['key_algorithm'] !== $certificate->effectiveKeyAlgorithm()->label())
                                    <span class="muted cert-next-alg">下次续期将使用 {{ $certificate->effectiveKeyAlgorithm()->label() }}</span>
                                @endif
                            @elseif ($certificate->source->autoRenews())
                                {{ $certificate->effectiveKeyAlgorithm()->label() }}（待签发）
                            @else
                                尚未签发
                            @endif
                        </dd>
                    </div>
                    @if ($inspection)
                        <div><dt>签名算法</dt><dd>{{ $inspection['signature_algorithm'] }}</dd></div>
                        <div><dt>签发机构</dt><dd>{{ $inspection['issuer_label'] }}</dd></div>
                        @if ($inspection['valid_from'])
                            <div><dt>生效时间</dt><dd>{{ $inspection['valid_from']->toDateTimeString() }} UTC</dd></div>
                        @endif
                    @endif
                    <div><dt>到期时间</dt><dd>{{ $certificate->expires_at?->toDateTimeString() ?? '尚未签发' }} UTC</dd></div>
                    <div><dt>材料版本</dt><dd>v{{ $certificate->revision }}</dd></div>
                    @if ($inspection && $inspection['fingerprint_sha256'])
                        <div><dt>SHA-256 指纹</dt><dd><code class="cert-fingerprint">{{ $inspection['fingerprint_sha256'] }}</code></dd></div>
                    @endif
                </dl>
                @if ($certificate->last_error)<p class="field-error" role="alert">{{ $certificate->last_error }}</p>@endif
                @if ($certificate->source->autoRenews())
                    <form method="post" action="{{ route('certificates.renew', $certificate) }}" aria-label="手动续期 {{ $certificate->name }}">
                        @csrf
                        <button class="button button-secondary" type="submit">立即续期并下发</button>
                        <p class="field-hint">成功后递增材料版本，引用节点在下次约 60 秒配置同步时收到新证书。</p>
                    </form>
                @endif
                <div class="cert-chain-section">
                    <div class="section-heading">
                        <h2>证书链</h2>
                        @if ($inspection)
                            <span @class([
                                'badge',
                                'badge-active' => $inspection['chain_status'] === 'complete',
                                'badge-warning' => in_array($inspection['chain_status'], ['self_signed', 'incomplete', 'mismatch'], true),
                                'badge-inactive' => $inspection['chain_status'] === 'expired',
                            ])>共 {{ $inspection['chain_count'] }} 级 · {{ $inspection['chain_status_label'] }}</span>
                        @endif
                    </div>
                    @if ($inspection)
                        <ol class="cert-chain-list">
                            @foreach ($inspection['chain'] as $entry)
                                <li class="cert-chain-item">
                                    <div class="cert-chain-head">
                                        <span class="cert-chain-title">#{{ $entry['index'] }} {{ $entry['role'] }}</span>
                                        <span class="node-multiplier">{{ $entry['key_algorithm'] }}</span>
                                    </div>
                                    <p class="cert-chain-subject">{{ $entry['subject_label'] }}</p>
                                    <p class="muted cert-chain-meta">签发者：{{ $entry['issuer_label'] }}</p>
                                    <p class="muted cert-chain-meta">签名：{{ $entry['signature_algorithm'] }}</p>
                                    @if ($entry['valid_to'])
                                        <p @class(['cert-chain-meta', 'muted' => ! $entry['is_expired'], 'field-error' => $entry['is_expired']])>有效期至：{{ $entry['valid_to']->toDateTimeString() }} UTC{{ $entry['is_expired'] ? '（已过期）' : '' }}</p>
                                    @endif
                                </li>
                            @endforeach
                        </ol>
                    @else
                        <p class="muted">尚未获取证书材料。</p>
                    @endif
                </div>
                <h2>引用节点</h2>
                @forelse ($certificate->nodes as $node)
                    <p><a class="table-action" href="{{ route('nodes.edit', $node) }}">{{ $node->name }}</a><br><span class="muted">{{ $node->vps->name }} · {{ $node->server_name }}</span></p>
                @empty
                    <p class="muted">尚未被节点使用。</p>
                @endforelse
                @if ($certificate->nodes->isEmpty())
                    <form class="form-stack" method="post" action="{{ route('certificates.destroy', $certificate) }}" aria-label="删除证书 {{ $certificate->name }}">
                        @csrf
                        @method('delete')
                        <label class="checkbox-label" for="confirm-delete"><input id="confirm-delete" type="checkbox" required><span>确认删除此未引用证书</span></label>
                        <button class="button button-danger" type="submit">删除证书</button>
                    </form>
                @endif
            @else
                <p class="eyebrow">三种来源</p><h2>一处管理，多节点复用</h2>
                <ol class="guide-steps">
                    <li><strong>上传</strong><span class="muted">适合已有证书；替换材料后自动进入引用节点的下次配置同步。</span></li>
                    <li><strong>自签</strong><span class="muted">适合内部测试；客户端会跳过证书校验，请勿用于需要身份认证的公网服务。</span></li>
                    <li><strong>DNS-01</strong><span class="muted">支持通配符，Cloudflare Token 只存于面板，不下发到节点。</span></li>
                </ol>
            @endif
        </aside>
    </div>
@endsection
