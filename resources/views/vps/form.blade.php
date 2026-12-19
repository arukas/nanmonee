@extends('layouts.app')
@section('title', $vps->exists ? '编辑 VPS' : '新建 VPS')
@section('description', $vps->exists ? $vps->name : '登记承载节点的服务器。')

@section('header-action')
    <div class="form-actions">
        <a class="button button-secondary" href="{{ $vps->exists ? route('vps.show', $vps) : route('vps.index') }}">{{ $vps->exists ? '返回 VPS 详情' : '返回 VPS 列表' }}</a>
    </div>
@endsection

@section('content')
    <div class="content-grid">
        <section class="panel form-panel">
            <h2>服务器信息</h2>
            <form class="form-stack" method="post" action="{{ $vps->exists ? route('vps.update', $vps) : route('vps.store') }}">
                @csrf
                @if ($vps->exists) @method('put') @endif
                <x-field name="name" label="VPS 名称" :value="$vps->name" maxlength="100" placeholder="例如：西雅图 01" hint="仅用于管理显示，不要求唯一。" required />
                <x-field name="country_code" label="订阅地区（可选）" :value="$vps->country_code" list="vps-countries" maxlength="2" placeholder="例如：JP" hint="选择常用地区或输入 ISO 3166-1 两位代码。留空时自动识别机房，未知地区不显示旗帜。" />
                <datalist id="vps-countries">
                    @foreach (['HK' => '香港', 'TW' => '台湾', 'MO' => '澳门', 'CN' => '中国大陆', 'JP' => '日本', 'KR' => '韩国', 'SG' => '新加坡', 'US' => '美国', 'CA' => '加拿大', 'GB' => '英国', 'DE' => '德国', 'AU' => '澳大利亚'] as $code => $region)
                        <option value="{{ $code }}">{{ $region }}</option>
                    @endforeach
                </datalist>
                <x-field name="public_address" label="公网地址" :value="$vps->public_address" maxlength="253" placeholder="例如：node.example.com" hint="默认连接地址；域名或 IP，不含协议、端口、路径或尾随点。修改后继承该地址的节点订阅随之变化。" required />
                <div class="field">
                    <input type="hidden" name="auto_sync_public_address" value="0">
                    <label class="checkbox-label" for="auto_sync_public_address">
                        <input id="auto_sync_public_address" name="auto_sync_public_address" type="checkbox" value="1" @checked((bool) old('auto_sync_public_address', $vps->auto_sync_public_address))>
                        <span>公网地址为 IP 时自动跟随 Agent 通信 IP</span>
                    </label>
                    <p class="field-hint">服务商更换服务器 IP 后，在线节点持续从同协议族的新公网 IP 通信满 {{ \App\Services\VpsAddressSync::CONFIRMATION_SECONDS }} 秒即自动更新公网地址并记录审计。公网地址为域名时不会改写；使用中转或固定入口 IP 时请取消勾选。</p>
                </div>
                <fieldset class="form-stack">
                    <legend>大陆三网线路与整机标称带宽</legend>
                    <p class="field-hint">所属节点共用这些参数。每家运营商选一条线路，默认去回程一致，留空可隐藏。</p>
                    @foreach (\App\Models\Vps::CARRIERS as $field => $carrier)
                        <div class="field">
                            <label for="{{ $field }}">{{ $carrier }}线路</label>
                            <select id="{{ $field }}" name="{{ $field }}" aria-invalid="{{ $errors->has($field) ? 'true' : 'false' }}">
                                <option value="">未配置</option>
                                @foreach (\App\Models\Vps::routeOptions($field) as $route)
                                    <option value="{{ $route }}" @selected(old($field, $vps->$field) === $route)>{{ $route }}</option>
                                @endforeach
                            </select>
                            @error($field)<span class="field-error">{{ $message }}</span>@enderror
                        </div>
                    @endforeach
                    <x-field name="ingress_mbps" label="整机入站（Mbps）" :value="$vps->ingress_mbps" inputmode="numeric" pattern="[0-9]+" />
                    <x-field name="egress_mbps" label="整机出站（Mbps）" :value="$vps->egress_mbps" inputmode="numeric" pattern="[0-9]+" />
                </fieldset>
                <div class="field">
                    <label for="notes">备注（可选）</label>
                    <textarea id="notes" name="notes" maxlength="1000" rows="3" aria-invalid="{{ $errors->has('notes') ? 'true' : 'false' }}" aria-describedby="notes-help">{{ old('notes', $vps->notes) }}</textarea>
                    <p id="notes-help" @class(['field-hint', 'field-error' => $errors->has('notes')])>{{ $errors->first('notes') ?: '仅管理员可见，不超过 1000 个字符。' }}</p>
                </div>
                @if ($vps->exists && ($inheritedCount ?? 0) > 0)
                    <p class="field-hint">当前有 {{ $inheritedCount }} 个节点继承此公网地址；保存地址变更会同步影响它们的订阅。</p>
                @endif
                <div class="form-actions"><button class="button button-primary" type="submit">{{ $vps->exists ? '保存 VPS' : '创建 VPS' }}</button></div>
            </form>
        </section>
        <aside class="panel guide-panel">
            @if ($vps->exists)
                <div class="section-heading">
                    <h2>VPS 状态</h2>
                    <span @class(['badge', 'badge-active' => $vps->is_active, 'badge-inactive' => ! $vps->is_active])>{{ $vps->is_active ? '已启用' : '已停用' }}</span>
                </div>
                <form class="form-stack" method="post" action="{{ route('vps.status', $vps) }}">
                    @csrf
                    @method('patch')
                    <input type="hidden" name="is_active" value="{{ $vps->is_active ? '0' : '1' }}">
                    <div class="form-actions">
                        <button @class(['button', 'button-danger' => $vps->is_active, 'button-secondary' => ! $vps->is_active]) type="submit">{{ $vps->is_active ? '停用 VPS' : '启用 VPS' }}</button>
                    </div>
                </form>
                @if ($vps->is_active)
                    <p class="field-hint">停用 VPS 会同时停用其下全部已启用节点（当前 {{ $activeNodesCount ?? 0 }} 个）。</p>
                @else
                    <p class="field-hint">重新启用 VPS 不会自动恢复其下节点，请按需手动启用。</p>
                @endif
            @endif
            <h2>说明</h2>
            <ol class="guide-steps">
                <li><strong>VPS 只是服务器归属</strong><span class="muted">不保存 SSH 凭证、不执行远程管理，也不合并节点进程。</span></li>
                <li><strong>节点独立部署</strong><span class="muted">同一 VPS 可有多个相同协议节点，名称、端口、访问组和密钥分别配置。</span></li>
                <li><strong>地址继承</strong><span class="muted">节点留空连接地址即继承这里；独立域名节点在节点表单中覆盖。</span></li>
                <li><strong>有节点时不能删除</strong><span class="muted">迁移节点通过停用旧节点、在目标 VPS 新建完成。</span></li>
            </ol>
        </aside>
    </div>
@endsection
