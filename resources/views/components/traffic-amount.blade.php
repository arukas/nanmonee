@props(['bytes', 'raw' => false])

<span class="tabular">{{ number_format($bytes / \App\Models\MemberAssignment::BYTES_PER_GIB, 2, '.', ',') }} <span class="usage-unit">GiB</span></span>
@if ($raw)
    <span class="traffic-raw muted">{{ $bytes }} 字节</span>
@endif
