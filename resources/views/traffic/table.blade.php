<section class="panel list-panel" aria-label="{{ $heading }}">
    <div class="list-toolbar"><h2>{{ $heading }} <span class="count">{{ $rows->total() }}</span></h2></div>
    <div class="table-scroll" tabindex="0" role="region" aria-label="{{ $heading }}表格，可横向滚动">
        <table class="table-cards">
            <thead><tr><th scope="col">{{ ['daily' => '入账日期', 'members' => '成员', 'nodes' => '节点'][$type] }}</th><th scope="col">上传</th><th scope="col">下载</th><th scope="col">合计</th></tr></thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <th scope="row">
                            <strong class="table-name">{{ $row['label'] }}</strong>
                            @if ($type === 'members')<span class="table-username muted">{{ $row['username'] }} · #{{ $row['id'] }}</span>@endif
                            @if ($type === 'nodes')<span class="table-username muted">#{{ $row['id'] }}</span>@endif
                        </th>
                        @foreach (['upload_bytes' => '上传', 'download_bytes' => '下载', 'total_bytes' => '合计'] as $key => $label)
                            <td data-label="{{ $label }}"><span class="table-cell-value"><x-traffic-amount :bytes="$row[$key]" :raw="true" /></span></td>
                        @endforeach
                    </tr>
                @empty
                    <tr><td colspan="4" class="empty-state"><h3>此范围暂无已入账流量</h3><p class="muted">可调整日期或筛选条件。没有入账记录不代表节点未产生流量。</p></td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($rows->hasPages())
        <nav class="pagination" aria-label="{{ $heading }}分页">
            <p class="muted">第 {{ $rows->currentPage() }} / {{ $rows->lastPage() }} 页 · 共 {{ $rows->total() }} 项</p>
            <div>
                @if ($rows->previousPageUrl())<a class="button button-secondary" href="{{ $rows->previousPageUrl() }}">上一页</a>@endif
                @if ($rows->nextPageUrl())<a class="button button-secondary" href="{{ $rows->nextPageUrl() }}">下一页</a>@endif
            </div>
        </nav>
    @endif
</section>
