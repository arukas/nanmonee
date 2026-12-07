@extends('layouts.app')
@section('title', $isAdmin ? '历史流量与汇总' : '我的历史流量')
@section('description', '按日期区间查看按节点倍率入账的上传和下载。')

@section('content')
    <section class="panel" aria-label="历史流量筛选">
        <h2>查询范围</h2>
        <form class="form-stack" method="get" action="{{ route('traffic.history') }}" data-traffic-filter-form>
            <div class="traffic-filters">
                <div class="field">
                    <label for="range">日期范围</label>
                    <select id="range" name="range" aria-describedby="range-help" aria-invalid="{{ $errors->has('range') ? 'true' : 'false' }}" data-traffic-range>
                        @foreach (['recent7' => '最近 7 天（含今天）', 'recent30' => '最近 30 天（含今天）', 'month' => '按月', 'custom' => '自定日期'] as $value => $label)
                            <option value="{{ $value }}" @selected(old('range', $range) === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <p id="range-help" class="field-hint">仅所选范围对应的日期字段生效。</p>
                </div>
                <div data-traffic-range-field="month"><x-field name="month" label="月份（按月时生效）" type="month" :value="$month" /></div>
                <div data-traffic-range-field="custom"><x-field name="start" label="开始日期（自定时生效）" type="date" :value="$start" /></div>
                <div data-traffic-range-field="custom"><x-field name="end" label="结束日期（自定时生效）" type="date" :value="$end" /></div>
                @if ($isAdmin)
                    @php($selectedMember = old('user_id', $memberId))
                    @php($selectedNode = old('node_id', $nodeId))
                    <div class="field">
                        <label for="user_id">成员</label>
                        <select id="user_id" name="user_id" aria-invalid="{{ $errors->has('user_id') ? 'true' : 'false' }}">
                            <option value="">全部成员</option>
                            @foreach ($members as $member)
                                <option value="{{ $member->id }}" @selected(is_scalar($selectedMember) && (string) $selectedMember === (string) $member->id)>{{ $member->name }} · {{ $member->username }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="node_id">节点</label>
                        <select id="node_id" name="node_id" aria-invalid="{{ $errors->has('node_id') ? 'true' : 'false' }}">
                            <option value="">全部节点</option>
                            @foreach ($nodes as $node)
                                <option value="{{ $node->id }}" @selected(is_scalar($selectedNode) && (string) $selectedNode === (string) $node->id)>{{ $node->name }} · #{{ $node->id }}</option>
                            @endforeach
                        </select>
                    </div>
                @endif
            </div>
            <div class="form-actions">
                <button class="button button-primary" type="submit">查询流量</button>
                <a class="button button-secondary" href="{{ route('traffic.history') }}">重置筛选</a>
            </div>
        </form>
        @if (! $errors->any())
            <p class="page-note">{{ $start }} 至 {{ $end }}，包含首尾两天。按首次成功接收入账时保存的业务日期查询；历史日期不随时区修改重算。当前业务时区：{{ $timezone }}。</p>
        @endif
    </section>

    @if (! $errors->any())
        <div class="usage-metrics">
            @foreach (['区间总用量' => 'total_bytes', '区间上传' => 'upload_bytes', '区间下载' => 'download_bytes'] as $label => $key)
                <section @class(['panel', 'usage-metric-total' => $key === 'total_bytes']) aria-label="{{ $label }}">
                    <h2>{{ $label }}</h2>
                    <div class="usage-value"><x-traffic-amount :bytes="$totals[$key]" :raw="true" /></div>
                </section>
            @endforeach
        </div>
        <p class="page-note">全部结果使用上述日期和筛选条件，与个人当前重置周期分开计算。只统计已确认入账的流量；未上报或尚未入账的用量不在其中。</p>
        <div class="traffic-tables">
            @foreach (['daily' => '每日流量', 'members' => '成员汇总', 'nodes' => '节点汇总'] as $type => $heading)
                @if ($isAdmin || $type === 'daily')
                    @include('traffic.table', ['rows' => $tables[$type]])
                @endif
            @endforeach
        </div>
    @endif
@endsection
