@extends('layouts.app')
@section('title', '探针地址')
@section('description', '维护节点要测量延迟的目标地址。')

@section('content')
    <section class="panel list-panel" aria-label="探针地址列表">
        <div class="list-toolbar">
            <h2>探针地址 <span class="count">{{ $targets->count() }}</span></h2>
        </div>
        <p class="page-note">每个启用中的节点都会测量下列全部地址。ICMP 只填主机；TCP / HTTP / HTTPS 可带端口，省略时用各协议默认端口。</p>
        <div class="table-scroll" tabindex="0" role="region" aria-label="探针地址表格，可横向滚动">
            <table>
                <thead>
                    <tr>
                        <th scope="col">名称</th>
                        <th scope="col">协议</th>
                        <th scope="col">目标</th>
                        <th scope="col">间隔</th>
                        <th scope="col">状态</th>
                        <th scope="col"><span class="sr-only">操作</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($targets as $target)
                        <tr>
                            <td><strong class="table-name">{{ $target->name }}</strong></td>
                            <td>{{ $target->type->label() }}</td>
                            <td class="tabular">{{ $target->target }}</td>
                            <td class="tabular">{{ $target->interval_seconds }} 秒</td>
                            <td><span @class(['badge', 'badge-active' => $target->is_active, 'badge-inactive' => ! $target->is_active])>{{ $target->is_active ? '已启用' : '已停用' }}</span></td>
                            <td>
                                <form method="post" action="{{ route('probes.destroy', $target) }}" onsubmit="return confirm('确定移除「{{ $target->name }}」？该地址的测量结果会一并删除。');">
                                    @csrf
                                    @method('delete')
                                    <button class="table-action" type="submit">移除</button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty-state">
                                <span class="empty-symbol" aria-hidden="true">＋</span>
                                <h3>还没有探针地址</h3>
                                <p class="muted">添加后，所有启用中的节点会在下一个周期开始测量。</p>
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <div class="content-grid">
        <section class="panel form-panel">
            <h2>添加探针地址</h2>
            <form class="form-stack" method="post" action="{{ route('probes.store') }}">
                @csrf
                <x-field name="name" label="名称" maxlength="64" placeholder="例如：上海电信" required />
                <label class="field">
                    <span>协议</span>
                    <select name="type" required>
                        @foreach (App\Enums\ProbeType::cases() as $type)
                            <option value="{{ $type->value }}" @selected(old('type') === $type->value)>{{ $type->label() }}</option>
                        @endforeach
                    </select>
                </label>
                <x-field name="target" label="目标" maxlength="255" placeholder="例如：1.1.1.1 或 example.com:443" required />
                <x-field name="interval_seconds" label="测量间隔（秒）" type="number" value="60" min="10" max="3600" required />
                <x-field name="timeout_ms" label="超时（毫秒）" type="number" value="3000" min="500" max="10000" required />
                <x-field name="sort_order" label="排序" type="number" value="0" min="0" max="65535" required />
                <label class="field field-inline">
                    <input type="checkbox" name="is_active" value="1" checked>
                    <span>启用</span>
                </label>
                <div class="form-actions"><button class="button button-primary" type="submit">添加地址</button></div>
            </form>
        </section>

        <aside class="panel guide-panel">
            <p class="eyebrow">测量说明</p>
            <h2>节点主动测量</h2>
            <ol class="guide-steps">
                <li><strong>节点发起</strong><span class="muted">测量由节点执行，不使用第三方探针；结果只代表该节点到目标的链路。</span></li>
                <li><strong>三种方式</strong><span class="muted">ICMP 用回包往返；TCP 用三次握手耗时；HTTP / HTTPS 用完整请求，成功为 2xx / 3xx。</span></li>
                <li><strong>保留最新</strong><span class="muted">每个地址每个节点只保留最近一次测量，不累积历史。</span></li>
            </ol>
        </aside>
    </div>

    <section class="panel" aria-label="最新测量结果">
        <h2>最新测量结果</h2>
        @if ($targets->isEmpty())
            <p class="muted">添加地址后这里会显示各节点的延迟。</p>
        @elseif ($nodes->isEmpty())
            <p class="muted">还没有启用中的节点。</p>
        @else
            <div class="table-scroll" tabindex="0" role="region" aria-label="探针结果矩阵，可横向滚动">
                <table>
                    <thead>
                        <tr>
                            <th scope="col">目标</th>
                            @foreach ($nodes as $node)
                                <th scope="col">{{ $node->name }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($targets as $target)
                            <tr>
                                <th scope="row">{{ $target->name }}<span class="muted block">{{ $target->type->label() }} · {{ $target->target }}</span></th>
                                @foreach ($nodes as $node)
                                    @php($result = ($results[$target->id] ?? collect())->firstWhere('node_id', $node->id))
                                    <td class="tabular">
                                        @if ($result === null)
                                            <span class="muted">未测量</span>
                                        @elseif ($result->latency_ms !== null)
                                            {{ number_format($result->latency_ms, 0) }} ms
                                        @else
                                            <span class="muted">{{ $result->error ?? '失败' }}</span>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>
@endsection
