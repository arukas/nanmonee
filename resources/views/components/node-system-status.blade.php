@props(['node', 'compact' => false])
@php($status = $node->systemStatus)
@if ($status === null)
    <span class="badge badge-inactive">未上报</span>
@elseif ($compact)
    @php($disk = $status->primaryDisk())
    <span class="tabular">CPU {{ number_format($status->cpu_percent, 1) }}%</span><span class="muted block tabular">内存 {{ number_format($status->memoryPercent(), 1) }}% · 磁盘 {{ $disk === null ? '—' : number_format($disk['percent'], 1).'%' }}</span>
    <span class="muted block">{{ $status->cpu_cores }} 核 · {{ \Illuminate\Support\Number::fileSize($status->memory_total_bytes) }} · {{ $status->os ?: '未知系统' }}</span>
@else
<dl class="grid grid-cols-2 gap-3">
    <div>
        <dt class="muted text-sm">CPU</dt>
        <dd class="tabular">{{ number_format($status->cpu_percent, 1) }}% · {{ $status->cpu_cores }} 核</dd>
    </div>
    <div>
        <dt class="muted text-sm">内存</dt>
        <dd class="tabular">{{ number_format($status->memoryPercent(), 1) }}% · {{ \Illuminate\Support\Number::fileSize($status->memory_used_bytes) }} / {{ \Illuminate\Support\Number::fileSize($status->memory_total_bytes) }}</dd>
    </div>
    <div>
        <dt class="muted text-sm">负载</dt>
        <dd class="tabular">{{ number_format($status->load_one, 2) }} / {{ number_format($status->load_five, 2) }} / {{ number_format($status->load_fifteen, 2) }}</dd>
    </div>
    <div>
        <dt class="muted text-sm">系统</dt>
        <dd>{{ $status->os ?: '—' }}<span class="muted block">{{ $status->kernel ?: '—' }} · {{ $status->arch ?: '—' }}</span></dd>
    </div>
</dl>
@php($disk = $status->primaryDisk())
@if ($disk !== null)
    <p class="field-hint tabular">磁盘最满 {{ $disk['mount'] }}：{{ number_format($disk['percent'], 1) }}%（{{ \Illuminate\Support\Number::fileSize($disk['used_bytes']) }} / {{ \Illuminate\Support\Number::fileSize($disk['total_bytes']) }}）</p>
@else
    <p class="field-hint">{{ $status->disk_error ?: '未读到磁盘信息' }}</p>
@endif
@if ($status->virtualization)
    <p class="field-hint">{{ $status->hostname ?: '—' }} · {{ $status->virtualization }} · {{ $status->cpu_model ?: '未知 CPU' }}</p>
@endif
<p class="field-hint">采样（UTC）：<time datetime="{{ $status->sampled_at->toIso8601String() }}">{{ $status->sampled_at->format('Y-m-d H:i:s') }}</time> · agent {{ $status->agent_version }} · 运行 {{ $status->uptimeLabel() }}</p>
@endif
