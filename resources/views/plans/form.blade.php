@extends('layouts.app')
@section('title', $plan->exists ? '编辑套餐模板' : '新建套餐模板')
@section('description', $plan->exists ? $plan->name : '为后续配发成员套餐准备默认值。')

@section('header-action')
    <a class="button button-secondary" href="{{ route('plans.index') }}">返回模板列表</a>
@endsection

@section('content')
    <div class="content-grid">
        <section class="panel form-panel">
            <h2>模板信息</h2>
            <form class="form-stack" method="post" action="{{ $plan->exists ? route('plans.update', $plan) : route('plans.store') }}">
                @csrf
                @if ($plan->exists) @method('put') @endif
                <x-field name="name" label="模板名称" :value="$plan->name" maxlength="100" placeholder="例如：常用共享" required />
                <div class="field">
                    <label for="reset_mode">套餐模式与重置方式</label>
                    <select id="reset_mode" name="reset_mode" required aria-invalid="{{ $errors->has('reset_mode') ? 'true' : 'false' }}" aria-describedby="reset_mode-help">
                        @foreach ($modeGroups as $label => $modes)
                            <optgroup label="{{ $label }}">
                                @foreach ($modes as $mode)
                                    <option value="{{ $mode->value }}" @selected(old('reset_mode', $plan->reset_mode?->value ?? \App\Enums\ResetMode::SiteDefault->value) === $mode->value)>{{ $label }} · {{ $mode->label() }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                    <p id="reset_mode-help" @class(['field-hint', 'field-error' => $errors->has('reset_mode')])>{{ $errors->first('reset_mode') ?: '周期限额按业务时区每周一零点重置。切换模式保留已用流量，重新计算下次重置时间。' }}</p>
                </div>
                <input type="hidden" name="traditional_unlimited" value="0">
                <div class="field">
                    <label class="checkbox-label" for="quota_unlimited">
                        <input id="quota_unlimited" name="traditional_unlimited" type="checkbox" value="1" @checked(old('quota_unlimited', $plan->exists && $plan->quota_gib === null)) aria-describedby="quota_unlimited-help">
                        不限流量（仅传统套餐）
                    </label>
                    <p id="quota_unlimited-help" @class(['field-hint', 'field-error' => $errors->has('quota_unlimited')])>{{ $errors->first('quota_unlimited') ?: '不勾选时按下方额度限制；0 GiB 表示没有可用流量。' }}</p>
                </div>
                <x-field name="quota_gib" label="默认额度 / 每周额度（GiB）" :value="$plan->quota_gib" inputmode="numeric" maxlength="10" pattern="[0-9]+" hint="每周额度必填，须为 1–2147483647 GiB 的正整数。传统套餐允许 0 GiB。" placeholder="例如：100" />
                <x-field name="five_hour_quota_gib" label="5 小时额度（GiB，仅周期限额）" :value="$plan->five_hour_quota_gib" inputmode="numeric" maxlength="10" hint="留空关闭，填写正整数启用。可高于周额度，两项限额同时生效。" />
                <x-access-group-selection :groups="$accessGroups" :selected="$plan->exists ? $plan->accessGroups->modelKeys() : []" label="默认访问组" />
                <div class="form-actions"><button class="button button-primary" type="submit">{{ $plan->exists ? '保存模板' : '创建模板' }}</button></div>
            </form>
        </section>
        <aside class="panel guide-panel">
            @if ($plan->exists)
                <div class="section-heading">
                    <h2>模板状态</h2>
                    <span @class(['badge', 'badge-active' => $plan->is_active, 'badge-inactive' => ! $plan->is_active])>{{ $plan->is_active ? '已启用' : '已停用' }}</span>
                </div>
                <form class="form-stack" method="post" action="{{ route('plans.status', $plan) }}">
                    @csrf
                    @method('patch')
                    <input type="hidden" name="is_active" value="{{ $plan->is_active ? '0' : '1' }}">
                    <div class="form-actions"><button @class(['button', 'button-danger' => $plan->is_active, 'button-secondary' => ! $plan->is_active]) type="submit">{{ $plan->is_active ? '停用模板' : '重新启用' }}</button></div>
                </form>
            @else
                <p class="eyebrow">共享套餐</p>
                <h2>统一配置，成员实时绑定</h2>
            @endif
            <ol class="guide-steps">
                <li><strong>免费共享</strong><span class="muted">套餐定义额度、重置规则与访问组，不包含价格。</span></li>
                <li><strong>直接绑定</strong><span class="muted">给成员选择套餐后直接绑定生效，无需逐人自定义覆盖。</span></li>
                <li><strong>实时联动</strong><span class="muted">修改套餐的额度、重置方式或访问组会同步生效于所有绑定该套餐的成员；停用仅禁止新绑定。</span></li>
            </ol>
            <p class="muted">新模板创建后默认为启用。模板保留在列表中，可随时编辑或重新启用。</p>
        </aside>
    </div>
@endsection
