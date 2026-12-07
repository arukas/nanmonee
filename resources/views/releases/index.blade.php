@extends('layouts.app')
@section('title', '版本登记')
@section('description', '登记已发布并签名的 agent 版本；VPS 上的升级器按这里记录的摘要校验下载的文件。')

@section('header-action')
    <div class="form-actions">
        <a class="button button-secondary" href="{{ route('vps.index') }}">VPS 管理</a>
    </div>
@endsection

@section('content')
    <section class="panel list-panel" aria-label="版本列表">
        <div class="list-toolbar">
            <h2>版本 <span class="count">{{ $releases->count() }}</span></h2>
            <form method="post" action="{{ route('releases.sync') }}" aria-label="从 GitHub 同步所有尚未登记的 Release">
                @csrf
                <button class="button button-secondary" type="submit">从 GitHub 同步</button>
            </form>
        </div>
        @if (session('release_sync_skipped'))
            <div class="feedback feedback-error" role="alert">
                <strong>部分 Release 未同步</strong>
                <ul>
                    @foreach (session('release_sync_skipped') as $skipped)
                        <li><strong>{{ $skipped['version'] }}</strong>：{{ $skipped['reason'] }}</li>
                    @endforeach
                </ul>
            </div>
        @endif
        <p class="page-note">面板不构建、不托管发布包：这里只记录版本号、下载目录与三个文件的 SHA-256。升级器下载后逐个校验，摘要不符即中止并保留原版本。</p>
        <p class="page-note">同步读取 <a href="{{ \App\Models\NodeRelease::githubReleasesUrl() }}">GitHub Releases</a> 的全部正式及预发布版本，忽略草稿。已有版本保持原样，缺少资产或有效摘要的版本不会登记，也不会自动触发 VPS 升级。</p>
        <div class="table-scroll" tabindex="0" role="region" aria-label="版本表格">
            <table class="table-cards release-table">
                <thead>
                    <tr>
                        <th scope="col">版本</th>
                        <th scope="col">下载目录</th>
                        <th scope="col">已指向的 VPS</th>
                        <th scope="col">状态</th>
                        <th scope="col">备注</th>
                        <th scope="col"><span class="sr-only">操作</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($releases as $release)
                        <tr>
                            <th scope="row"><strong class="table-name tabular">{{ $release->version }}</strong></th>
                            <td data-label="下载目录" class="tabular"><span class="table-cell-value">{{ $release->download_base }}</span></td>
                            <td data-label="已指向的 VPS" class="tabular"><span class="table-cell-value">{{ $usage[$release->id]->vps_count ?? 0 }}</span></td>
                            <td data-label="状态"><span class="table-cell-value"><span @class(['badge', 'badge-active' => $release->is_active, 'badge-inactive' => ! $release->is_active])>{{ $release->is_active ? '可用' : '已停用' }}</span></span></td>
                            <td data-label="备注"><span class="table-cell-value">{{ $release->notes ?: '—' }}</span></td>
                            <td class="table-actions-cell">
                                @if ($release->is_active)
                                    <form method="post" action="{{ route('releases.retire', $release) }}" onsubmit="return confirm('停用版本 {{ $release->version }}？已指向它的 VPS 不受影响，但不能再选择它为新目标。');">
                                        @csrf
                                        @method('patch')
                                        <button class="table-action" type="submit">停用</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty-state">
                                <span class="empty-symbol" aria-hidden="true">＋</span>
                                <h3>还没有登记版本</h3>
                                <p class="muted">发布 nanmonee-node 后，把版本号、下载目录与三个文件的 SHA-256 登记到这里。</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel form-panel" aria-label="登记版本">
        <h2>登记版本</h2>
        <form class="form-stack" method="post" action="{{ route('releases.store') }}">
            @csrf
            <x-field name="version" label="版本号" maxlength="32" placeholder="例如：0.11.0" required />
            <p class="field-hint">必须是 agent 会上报的版本号，例如 <code>0.11.0</code> 或 <code>0.11.0-n1</code>。</p>
            <x-field name="download_base" label="下载目录（https，留空用 GitHub 发布）" maxlength="255" placeholder="{{ \App\Models\NodeRelease::githubDownloadBase('0.11.0-n1') }}" />
            <p class="field-hint">留空即按版本号拼出 GitHub 发布的资源目录，例如 <code>{{ \App\Models\NodeRelease::githubDownloadBase('0.11.0-n1') }}</code>；升级器会在此目录下取 <code>nanmonee-node</code>、<code>nanmonee-node-updater</code> 和 <code>nanmonee-nodectl</code> 三个文件。只有产物放在别处时才需要填写。</p>
            <x-field name="node_sha256" label="nanmonee-node SHA-256" maxlength="64" required />
            <x-field name="updater_sha256" label="nanmonee-node-updater SHA-256" maxlength="64" required />
            <x-field name="nodectl_sha256" label="nanmonee-nodectl SHA-256" maxlength="64" required />
            <x-field name="notes" label="备注" maxlength="500" />
            <div class="form-actions">
                <button class="button button-primary" type="submit">登记版本</button>
            </div>
        </form>
    </section>
@endsection
