@extends('layouts.app')
@section('title', $node->exists ? '编辑节点配置' : '新建节点配置')
@section('description', $node->exists ? $node->name : '在指定 VPS 下创建独立节点。')

@php($vps = $vps ?? $node->vps)
@php($selectedProtocol = old('protocol', $node->protocol?->value))
@php($certificateTls = \App\Enums\NodeProtocol::tryFrom((string) $selectedProtocol)?->usesCertificateFiles() ?? false)
@php($selectedCertificateId = old('certificate_id', $node->certificate_id))
@php($warpSummary = \App\NodeApi\WarpConfig::summary($node->warp_config))

@section('header-action')
    <div class="form-actions">
    @if ($node->exists)
        <a class="button button-secondary" href="{{ route('traffic.history', ['node_id' => $node->id]) }}">历史流量</a>
        <a class="button button-secondary" href="{{ route('nodes.deploy', $node) }}">部署说明</a>
    @endif
    <a class="button button-secondary" href="{{ route('vps.show', $vps) }}">返回 VPS 详情</a>
    </div>
@endsection

@section('content')
    <div class="content-grid">
        <section class="panel form-panel">
            <h2>连接参数</h2>
            <p class="field-hint">所属 VPS：<strong>{{ $vps->name }}</strong> · {{ $vps->public_address }}@if (! $vps->is_active)（已停用）@endif。节点创建后不能更换 VPS 或协议。</p>
            @if ($specs = $vps->networkSpecs())
                <p class="field-hint">所属 VPS：{{ implode(' · ', $specs) }}</p>
            @endif
            <form class="form-stack long-form" method="post" action="{{ $node->exists ? route('nodes.update', $node) : route('nodes.store', $vps) }}">
                @csrf
                @if ($node->exists) @method('put') @endif
                <section class="form-section">
                    <h3>基础连接</h3>
                    <x-field name="name" label="节点名称" :value="$node->name" maxlength="100" required />
                    <div class="field">
                        <label for="protocol">协议</label>
                        <select id="protocol" name="protocol" required aria-invalid="{{ $errors->has('protocol') ? 'true' : 'false' }}" aria-describedby="protocol-help">
                            @foreach ($node->exists ? [$node->protocol] : \App\Enums\NodeProtocol::cases() as $protocol)
                                <option value="{{ $protocol->value }}" @selected($selectedProtocol === $protocol->value)>{{ $protocol->label() }}</option>
                            @endforeach
                        </select>
                        <p id="protocol-help" @class(['field-hint', 'field-error' => $errors->has('protocol')])>{{ $errors->first('protocol') ?: '保存后不能更换协议；需要更换时请在目标 VPS 新建节点。' }}</p>
                    </div>
                    <x-field name="port" label="节点监听端口" :value="$node->port ?? 31443" inputmode="numeric" maxlength="5" pattern="[0-9]+" hint="1–65535，同一 VPS 内 TCP 与 UDP 分别占用。" details="停用节点仍保留端口。" required />
                    <x-field name="connect_address" label="连接地址覆盖（可选）" :value="$node->connect_address" maxlength="253" placeholder="留空继承 {{ $vps->public_address }}" hint="留空继承 VPS 公网地址。" details="只有节点使用独立连接域名时填写；修改 VPS 地址会同步影响所有继承地址的节点。" />
                    <x-field name="connect_port" label="公网连接端口（可选）" :value="$node->connect_port" inputmode="numeric" maxlength="5" pattern="[0-9]+" hint="经 HAProxy 等转发时填写公网入口端口。留空时订阅使用节点监听端口。" />
                    <fieldset class="form-stack" data-node-protocol="hysteria2" @if ($selectedProtocol !== \App\Enums\NodeProtocol::Hysteria2->value) hidden disabled @endif>
                        <legend>Hysteria2 连接增强</legend>
                        <div class="field">
                            <label for="hysteria2_obfs_action">Salamander 混淆</label>
                            <select id="hysteria2_obfs_action" name="hysteria2_obfs_action" aria-describedby="obfs-action-help" aria-invalid="{{ $errors->has('hysteria2_obfs_action') ? 'true' : 'false' }}">
                                <option value="">保持当前设置（{{ $node->hysteria2ObfsType() === 'salamander' ? '已启用' : '已关闭' }}）</option>
                                <option value="set" @selected(old('hysteria2_obfs_action') === 'set')>设置指定密码</option>
                                <option value="rotate" @selected(old('hysteria2_obfs_action') === 'rotate')>生成新密码并启用</option>
                                <option value="disable" @selected(old('hysteria2_obfs_action') === 'disable')>关闭混淆</option>
                            </select>
                            <p id="obfs-action-help" class="field-hint">{{ $errors->first('hysteria2_obfs_action') ?: '变更生效后，客户端需刷新订阅。' }}</p>
                        </div>
                        <x-field name="hysteria2_obfs_password" label="指定新密码" type="password" autocomplete="new-password" minlength="4" maxlength="256" hint="选择“设置指定密码”时填写，4–256 个字符。" />
                        <x-field name="hysteria2_ports" label="Hysteria2 端口跳跃范围（可选）" :value="$node->hysteria2_ports" maxlength="11" pattern="[0-9]+-[0-9]+" placeholder="50001-54999" hint="填写起始-结束端口；留空禁用端口跳跃。" details="订阅会携带该范围，Agent 仍监听单个 UDP 端口。VPS 必须把整个公网 UDP 范围转发到节点监听端口，否则跳跃到其他端口将无法连接。" />
                        <x-field name="hysteria2_up_mbps" label="Hysteria2 上行带宽（Mbps，可选）" :value="$node->hysteria2_up_mbps" inputmode="numeric" maxlength="6" pattern="[0-9]+" placeholder="例如：100" hint="1–100000 的整数；留空时订阅不指定上行带宽。" details="仅写入 Mihomo 与 sing-box 订阅，不改变节点端限速；上下行均留空时客户端保持默认 BBR。" />
                        <x-field name="hysteria2_down_mbps" label="Hysteria2 下行带宽（Mbps，可选）" :value="$node->hysteria2_down_mbps" inputmode="numeric" maxlength="6" pattern="[0-9]+" placeholder="例如：500" hint="1–100000 的整数；留空时订阅不指定下行带宽。" details="仅写入订阅（Mihomo、sing-box 与 Quantumult X 的 download-bandwidth），不改变节点端限速。" />
                    </fieldset>
                </section>
                <section class="form-section">
                    <h3>安全与握手</h3>
                    <x-field name="server_name" label="TLS / Reality SNI" :value="$node->server_name ?? ($certificateTls ? '' : 'www.apple.com')" maxlength="253" hint="证书或 Reality 握手目标使用的域名。" details="Hysteria2 / AnyTLS / TUIC 填写证书覆盖的域名；Reality 填写与握手目标匹配的域名。" required />
                    <fieldset class="form-stack" data-node-protocol="vless" @if ($certificateTls) hidden disabled @endif>
                        <legend>Reality 参数</legend>
                        <x-field name="handshake_address" label="Reality 握手目标" :value="$node->handshake_address ?? 'www.apple.com'" maxlength="253" hint="默认目标已通过双客户端连接验收。" details="更换后需重新验收。支持域名或 IPv4。" required />
                        <x-field name="handshake_port" label="握手目标端口" :value="$node->handshake_port ?? 443" inputmode="numeric" maxlength="5" pattern="[0-9]+" required />
                    </fieldset>
                    <fieldset class="form-stack" data-node-protocol="hysteria2 anytls tuic" @if (! $certificateTls) hidden disabled @endif>
                        <legend>TLS 证书</legend>
                        @php($selectedCertIsSelfSigned = $certificates->contains(fn ($cert) => (string) $cert->id === (string) $selectedCertificateId && $cert->source === \App\Enums\CertificateSource::SelfSigned))
                        <div class="field">
                            <label for="certificate_id">面板证书（推荐）</label>
                            <select id="certificate_id" name="certificate_id" aria-invalid="{{ $errors->has('certificate_id') ? 'true' : 'false' }}" aria-describedby="certificate-id-help">
                                <option value="">节点文件路径（兼容模式）</option>
                                @foreach ($certificates as $certificate)
                                    @php($isSelfSigned = $certificate->source === \App\Enums\CertificateSource::SelfSigned)
                                    <option value="{{ $certificate->id }}" @if ($isSelfSigned) data-self-signed="1" @endif @selected((string) $selectedCertificateId === (string) $certificate->id)>@if ($isSelfSigned)⚠ [自签] @endif{{ $certificate->name }} · {{ implode(', ', $certificate->domains) }} · {{ $certificate->expires_at->toDateString() }} 到期</option>
                                @endforeach
                            </select>
                            <p id="certificate-id-help" @class(['field-hint', 'field-error' => $errors->has('certificate_id')])>{{ $errors->first('certificate_id') ?: '选择后由面板下发 PEM 并自动续期；留空则使用节点机上的绝对路径。' }} <a class="table-action" href="{{ route('certificates.create') }}">新建证书</a></p>
                            <div id="certificate-self-signed-warning" class="feedback feedback-warning self-signed-alert" role="alert" data-self-signed-warning @if (! $selectedCertIsSelfSigned) hidden @endif>
                                <x-icon name="warning" class="self-signed-alert-icon" />
                                <div>
                                    <strong>安全告警：已选择自签证书</strong>
                                    <p>自签证书不受公共信任，客户端订阅（Mihomo、sing-box、Quantumult X、v2rayN、Shadowrocket）将自动跳过 TLS 证书校验，存在被中间人攻击（MITM）的危险。仅建议用于内部测试，公网生产节点请改用受信任的上传证书或 Cloudflare DNS-01 证书。</p>
                                </div>
                            </div>
                        </div>
                        <fieldset class="form-stack" data-legacy-tls-files @if ($selectedCertificateId) hidden disabled @endif>
                            <legend>节点文件路径</legend>
                            <x-field name="tls_certificate_path" label="证书文件路径" :value="$node->tls_certificate_path" maxlength="1024" placeholder="/etc/nanmonee/tls/fullchain.pem" hint="节点服务器上的证书绝对路径。" details="证书需覆盖上方 SNI 域名。" required />
                            <x-field name="tls_private_key_path" label="私钥文件路径" :value="$node->tls_private_key_path" maxlength="1024" placeholder="/etc/nanmonee/tls/privkey.pem" hint="填写文件路径，无需上传私钥内容。" details="节点程序须有读取权限；此兼容模式的续期由节点服务器负责。" required />
                        </fieldset>
                    </fieldset>
                </section>
                <section class="form-section">
                    <h3>访问与排序</h3>
                    <x-field name="traffic_multiplier" label="流量倍率" type="number" inputmode="decimal" min="0" max="100" step="0.01" :value="$node->traffic_multiplier ?? '1.00'" hint="1 倍按原量，0 倍不扣额度。保存后应用于新入账的上传和下载。" required />
                    <x-field name="sort_order" label="排序" :value="$node->sort_order ?? 0" inputmode="numeric" maxlength="10" pattern="[0-9]+" hint="0–2147483647，数值越小越靠前。" required />
                    <x-access-group-selection :groups="$accessGroups" :selected="$node->exists ? $node->accessGroups->modelKeys() : []" label="允许使用此节点的访问组" />
                </section>
                <section class="form-section">
                    <h3>sing-box 出站规则与内置 WARP</h3>
                    <p class="field-hint">此处规则仅用于本节点，并在 <a class="table-action" href="{{ route('vps.outbound-rules.edit') }}">VPS 全局出站规则</a> 之后按数组顺序生效。内置 WARP 及路由规则需节点升级至 Agent 0.16.0 或更新版本；规则或 WARP 变更在成功同步时重载内核。</p>
                    @include('nodes.outbound-rules-field', [
                        'label' => '节点规则（JSON）',
                        'rules' => $node->outbound_rules ?? [],
                        'hint' => '支持 action: reject 或 action: route + outbound: warp / direct（可省略 action 直接写 outbound）；匹配字段支持 domain、domain_suffix、domain_keyword、domain_regex、port、ip_cidr、network（tcp/udp）、protocol（bittorrent，需 Agent 0.17.0+）。留空或 [] 清除。',
                        'example' => '[{"domain_suffix": ["google.com", "openai.com"], "outbound": "warp"}, {"port": 25, "action": "reject"}]',
                    ])
                    <fieldset class="form-stack">
                        <legend>内置 WARP 出口（sing-box WireGuard）</legend>
                        @if ($warpSummary)
                            <p class="field-hint">
                                当前已启用 WARP：入口 <code>{{ $warpSummary['endpoint'] }}</code> ·
                                地址 <code>{{ implode(', ', $warpSummary['addresses']) }}</code> ·
                                MTU {{ $warpSummary['mtu'] }} · Workers {{ $warpSummary['workers'] }} ·
                                Keepalive {{ $warpSummary['persistent_keepalive'] }}s ·
                                IPv6 {{ $warpSummary['ipv6_enabled'] ? '已启用' : '已禁用' }}@if ($warpSummary['has_reserved']) · 已设 Reserved @endif
                                （私钥加密保存，页面不回显）。
                            </p>
                        @else
                            <p class="field-hint">尚未配置 WARP。粘贴由 <code>wgcf generate</code> 生成的 <code>wgcf-profile.conf</code> 后，Agent 内置 sing-box 将通过用户态 WireGuard 协议栈直连 Cloudflare WARP（完整 TCP/UDP/QUIC，无需 root 或系统网卡）。同台 VPS 多个节点请各自使用独立 WARP 账号。</p>
                        @endif
                        <div class="field">
                            <label for="warp-profile">{{ $warpSummary ? '更换 wgcf-profile.conf（留空保留现有密钥）' : 'wgcf-profile.conf 内容（可选）' }}</label>
                            <textarea id="warp-profile" name="warp_profile" class="subscription-template" spellcheck="false" autocomplete="off" autocapitalize="off" maxlength="{{ \App\NodeApi\WarpConfig::MAX_PROFILE_LENGTH }}" placeholder="[Interface]&#10;PrivateKey = ...&#10;Address = 172.16.0.2/32&#10;MTU = 1280&#10;[Peer]&#10;PublicKey = ...&#10;AllowedIPs = 0.0.0.0/0, ::/0&#10;Endpoint = engage.cloudflareclient.com:2408" aria-invalid="{{ $errors->has('warp_profile') ? 'true' : 'false' }}" aria-describedby="warp-profile-help">{{ old('warp_profile') }}</textarea>
                            <p id="warp-profile-help" @class(['field-hint', 'field-error' => $errors->has('warp_profile')])>{{ $errors->first('warp_profile') ?: '自动解析 PrivateKey、PublicKey、Address、Endpoint、AllowedIPs、MTU 与 PersistentKeepalive，加密存库并安全下发。' }}</p>
                        </div>
                        <x-field name="warp_reserved" label="WARP Reserved / client_id（可选）" :value="old('warp_reserved')" maxlength="64" placeholder="如 1,2,3 或 [1,2,3] 或 wgcf client_id Base64" hint="仅部分账号需要；留空保留现值，填写 none 可清除。" />
                        <x-field name="warp_mtu" label="WARP MTU（可选）" :value="old('warp_mtu', $warpSummary['mtu'] ?? '')" inputmode="numeric" maxlength="4" pattern="[0-9]+" placeholder="1280" hint="576–1500，默认 1280。" />
                        <x-field name="warp_workers" label="WARP Workers（可选）" :value="old('warp_workers', $warpSummary['workers'] ?? '')" inputmode="numeric" maxlength="2" pattern="[0-9]+" placeholder="1" hint="1–16，默认 1（低配 VPS 建议保持 1）。" />
                        <x-field name="warp_persistent_keepalive" label="WARP PersistentKeepalive（秒，可选）" :value="old('warp_persistent_keepalive', $warpSummary['persistent_keepalive'] ?? '')" inputmode="numeric" maxlength="5" pattern="[0-9]+" placeholder="25" hint="0–65535，默认 25；填 0 关闭。" />
                        <div class="field">
                            <input type="hidden" name="warp_ipv6_enabled" value="0">
                            <label class="checkbox-label" for="warp_ipv6_enabled">
                                <input id="warp_ipv6_enabled" name="warp_ipv6_enabled" type="checkbox" value="1" @checked((bool) old('warp_ipv6_enabled', $warpSummary['ipv6_enabled'] ?? false))>
                                <span>启用 WARP IPv6 出站（需配置中包含 IPv6 Address）</span>
                            </label>
                        </div>
                        @if ($warpSummary)
                            <div class="field">
                                <label class="checkbox-label" for="warp_clear">
                                    <input id="warp_clear" name="warp_clear" type="checkbox" value="1" @checked((bool) old('warp_clear', false))>
                                    <span>清除本节点的 WARP 配置（请先移除节点规则中的 warp 出站）</span>
                                </label>
                            </div>
                        @endif
                    </fieldset>
                </section>
                <div class="form-actions form-actions-sticky"><button class="button button-primary" type="submit">{{ $node->exists ? '保存节点配置' : '创建节点配置' }}</button></div>
            </form>
        </section>
        <aside class="panel guide-panel guide-panel-sticky">
            @if ($node->exists)
                <div class="section-heading"><h2>配置状态</h2><span @class(['badge', 'badge-active' => $node->is_active, 'badge-inactive' => ! $node->is_active])>{{ $node->is_active ? '已启用' : '已停用' }}</span></div>
                <form class="form-stack" method="post" action="{{ route('nodes.status', $node) }}">
                    @csrf
                    @method('patch')
                    <input type="hidden" name="is_active" value="{{ $node->is_active ? '0' : '1' }}">
                    <div class="form-actions"><button @class(['button', 'button-danger' => $node->is_active, 'button-secondary' => ! $node->is_active]) type="submit" @disabled(! $node->is_active && ! $vps->is_active)>{{ $node->is_active ? '停用节点配置' : '启用节点配置' }}</button></div>
                    @if ($errors->has('is_active'))
                        <p class="field-hint field-error">{{ $errors->first('is_active') }}</p>
                    @elseif (! $vps->is_active)
                        <p class="field-hint">所属 VPS 已停用，请先启用该 VPS 后再启用节点。</p>
                    @endif
                </form>
                <h2>通信状态</h2>
                <x-node-communication :node="$node" />
                <p class="field-hint">默认每 60 秒同步，连续 {{ \App\Models\Node::COMMUNICATION_TIMEOUT_SECONDS }} 秒未成功通信视为离线。刷新页面更新状态；通信在线不代表内核运行或代理可用。</p>
                <h2>节点 API 密钥</h2>
                @if ($node->api_key_version)
                    <p class="field-hint">版本 {{ $node->api_key_version }} · {{ $node->api_key_rotated_at->format('Y-m-d H:i:s') }} UTC</p>
                    <a class="button button-secondary" href="{{ route('nodes.api-config', $node) }}">下载节点鉴权配置</a>
                    <p class="field-hint">自建 Go 节点：附件只含面板地址、密钥与队列目录；gRPC control 段与 {{ $node->protocol->usesReality() ? 'Reality 私钥' : 'TLS 私钥' }}需在节点机上单独保留，不会随附件导出。</p>
                @else
                    <p class="field-hint">尚未生成；旧节点需手动准备独立密钥。</p>
                @endif
                <form class="form-stack" method="post" action="{{ route('nodes.api-key.update', $node) }}">
                    @csrf
                    @method('put')
                    <input type="hidden" name="version" value="{{ $node->api_key_version }}">
                    <div class="field">
                        <label class="checkbox-label" for="confirm_rotation">
                            <input id="confirm_rotation" name="confirm_rotation" type="checkbox" value="1" required aria-describedby="api-key-help" aria-invalid="{{ $errors->has('confirm_rotation') ? 'true' : 'false' }}">
                            <span>{{ $node->api_key_version ? '确认撤销旧密钥，并重新配置节点程序。' : '确认为此节点生成独立 API 密钥。' }}</span>
                        </label>
                        <p id="api-key-help" class="field-hint">{{ $errors->first('confirm_rotation') ?: '密钥只用于此节点访问面板，不更换成员连接身份。' }}</p>
                    </div>
                    <div class="form-actions"><button class="button button-danger" type="submit">{{ $node->api_key_version ? '轮换节点密钥' : '生成节点密钥' }}</button></div>
                </form>
            @else
                <h2>新配置默认为停用</h2>
                <p class="page-note">确认保存的参数和访问范围后，再单独启用。</p>
            @endif
            <ol class="guide-steps">
                <li><strong>按访问组共享</strong><span class="muted">可绑定多个组；不选择表示尚未配置成员访问范围。</span></li>
                <li><strong>密钥受保护</strong><span class="muted">VLESS 创建时生成独立 Reality 密钥并加密保存；Hysteria2 / AnyTLS / TUIC 可选择加密托管的证书，或沿用节点文件路径。页面不返回私钥内容。</span></li>
                <li><strong>保留记录</strong><span class="muted">停用保留配置、绑定和操作记录；后续流量历史也按节点标识保留。</span></li>
            </ol>
            <details class="inline-details">
                <summary>同步与通信安全说明</summary>
                <p class="page-note">鉴权配置含秘密，请妥善保存。配置与有效用户默认每 60 秒同步；同步撤权后关闭该身份的 TCP/UDP 连接。节点停用或旧密钥被拒绝时，下次同步关闭该节点全部连接。轮换密钥后须更新节点配置并重启，保留流量队列。通信故障会延迟生效，启用不表示代理已可用。</p>
            </details>
        </aside>
    </div>

    @if ($node->exists)
        @include('vps.unlock', ['vps' => $vps, 'isNodeDetail' => true])
    @endif
@endsection
