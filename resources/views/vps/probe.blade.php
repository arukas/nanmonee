@php
    $nodes = $vps->nodes;
@endphp

<section class="panel" id="probe" aria-labelledby="probe-heading">
    <div class="section-heading">
        <h2 id="probe-heading">节点实测延迟</h2>
        <a class="button button-secondary" href="{{ route('probes.index') }}">管理探针地址</a>
    </div>
    <p class="page-note">延迟由各节点主动测量后上报，只代表该节点到目标的链路；每个地址每个节点保留最近一次结果。</p>

    @if ($probeTargets->isEmpty())
        <p class="muted">还没有探针地址。到<a href="{{ route('probes.index') }}">探针地址</a>添加后，节点会在下一个周期开始测量。</p>
    @elseif ($nodes->isEmpty())
        <p class="muted">此 VPS 还没有节点，因此没有实测结果。</p>
    @else
        <div class="table-scroll" tabindex="0" role="region" aria-label="节点实测延迟表，可横向滚动">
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
                    @foreach ($probeTargets as $target)
                        <tr>
                            <th scope="row">
                                {{ $target->name }}
                                <span class="muted block">{{ $target->type->label() }} · {{ $target->target }}</span>
                            </th>
                            @foreach ($nodes as $node)
                                @php($result = ($probeResults[$target->id] ?? collect())->firstWhere('node_id', $node->id))
                                <td class="tabular">
                                    @if ($result === null)
                                        <span class="muted">未测量</span>
                                    @elseif ($result->latency_ms !== null)
                                        {{ number_format($result->latency_ms, 0) }} ms
                                        <span class="muted block">{{ $result->sampled_at->format('m-d H:i') }}</span>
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
