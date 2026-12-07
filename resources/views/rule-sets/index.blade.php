@extends('layouts.app')
@section('title', '规则集管理')

@section('header-action')
    <a class="button button-primary" href="{{ route('rule-sets.create') }}">新建规则集</a>
@endsection

@section('content')
    <section class="panel list-panel" aria-label="规则集列表">
        @error('rule_set') <p class="field-error" role="alert">{{ $message }}</p> @enderror
        <div class="table-scroll" tabindex="0" role="region" aria-label="规则集表格，可横向滚动">
            <table class="table-cards">
                <thead><tr><th scope="col">标签及来源</th><th scope="col">状态</th><th scope="col"><span class="sr-only">操作</span></th></tr></thead>
                <tbody>
                    @forelse ($sets as $set)
                        <tr>
                            <th scope="row"><strong class="table-name">{{ $set->tag }}</strong><span class="muted table-secondary">{{ $set->url }}</span></th>
                            <td data-label="状态"><span @class(['badge', 'badge-active' => $set->is_active, 'badge-inactive' => ! $set->is_active])>{{ $set->is_active ? '已启用' : '已停用' }}</span></td>
                            <td class="table-actions-cell"><a class="table-action" href="{{ route('rule-sets.edit', $set) }}" aria-label="管理 {{ $set->tag }}">管理 →</a></td>
                        </tr>
                    @empty
                        <tr><td colspan="3" class="empty-state">还没有规则集</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $sets->links() }}
    </section>
@endsection
