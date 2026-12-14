@extends('layouts.app')
@php($context = \App\View\Components\MemberNavigation::context(request()))
@section('title', '成员套餐绑定')
@section('description', $member->name.' · '.$member->username)

@section('content')
    <x-member-navigation :member="$member" />
    <div class="content-grid">
        <section class="panel form-panel">
            <h2>{{ $assignment ? '绑定与调整套餐' : '绑定套餐' }}</h2>
            @if ($selectablePlans->isEmpty())
                <p class="page-note">没有启用的套餐，请先<a href="{{ route('plans.create') }}" target="_blank" rel="noopener noreferrer">新建套餐（新标签页）</a>或启用已有套餐。</p>
            @else
                <form class="form-stack" method="post" action="{{ route('members.assignment.update', ['member' => $member, ...$context]) }}">
                    @csrf
                    @method('put')
                    <input type="hidden" name="business_timezone" value="{{ $settings->business_timezone }}">
                    <div class="field">
                        <label for="plan_id">选择套餐</label>
                        <select id="plan_id" name="plan_id" required aria-invalid="{{ $errors->has('plan_id') ? 'true' : 'false' }}" aria-describedby="plan_id-help">
                            @if (! $assignment || $assignment->revoked_at)
                                <option value="">请选择套餐</option>
                            @endif
                            @php($rawPlanId = old('plan_id', $assignment && ! $assignment->revoked_at ? $assignment->plan_id : null))
                            @php($selectedPlanId = is_scalar($rawPlanId) ? (string) $rawPlanId : '')
                            @foreach ($selectablePlans as $option)
                                <option value="{{ $option->id }}" @selected($selectedPlanId === (string) $option->id)>
                                    {{ $option->name }}@if ($assignment && ! $assignment->revoked_at && $assignment->plan_id === $option->id){{ $option->is_active ? '（当前套餐）' : '（当前已停用套餐）' }}@endif · {{ $option->quota_gib === null ? '不限流量' : $option->quota_gib.' GiB' }} · {{ $option->reset_mode->label() }}
                                    @if ($option->reset_mode === \App\Enums\ResetMode::WeeklyMonday && $option->fiveHourQuotaBytes() !== null)
                                        · 5 小时 {{ $option->five_hour_quota_gib }} GiB
                                    @endif
                                </option>
                            @endforeach
                        </select>
                        <p id="plan_id-help" @class(['field-hint', 'field-error' => $errors->has('plan_id')])>{{ $errors->first('plan_id') ?: '选择套餐并保存即可直接写入绑定。成员额度、重置方式和访问组均实时跟随所绑定的套餐。' }}</p>
                    </div>
                    @if ($assignment && ! $assignment->plan->is_active && ! $assignment->revoked_at)
                        <p class="field-hint">当前绑定套餐已停用。保持原套餐可调整到期时间；撤销后重新绑定须选择启用的套餐。</p>
                    @endif
                    <x-field name="expires_at" :label="'到期时间（'.$settings->business_timezone.'）'" type="datetime-local" :value="$assignment?->expires_at?->setTimezone($settings->business_timezone)->format('Y-m-d\TH:i')" hint="留空表示长期有效；达到指定时刻后到期。延期只需修改此项并保存。" />
                    @if ($assignment)
                        <fieldset class="field" aria-describedby="usage_handling-help" aria-invalid="{{ $errors->has('usage_handling') ? 'true' : 'false' }}">
                            <legend>更换套餐时的当前计费周期流量处理</legend>
                            <label class="checkbox-label" for="usage_handling_keep">
                                <input id="usage_handling_keep" type="radio" name="usage_handling" value="keep" @checked(old('usage_handling', 'keep') === 'keep') required>
                                <span>继承当前计费周期流量记录 <span class="muted">（保留当前已用 <x-traffic-amount :bytes="$currentUsedBytes" />）</span></span>
                            </label>
                            <label class="checkbox-label" for="usage_handling_reset">
                                <input id="usage_handling_reset" type="radio" name="usage_handling" value="reset" @checked(old('usage_handling') === 'reset') required>
                                <span>重置当前计费周期流量为 0 <span class="muted">（仅更换为其他套餐时生效；清零当前上传与下载，保留历史记录与原分配日期锚点）</span></span>
                            </label>
                            <p id="usage_handling-help" @class(['field-hint', 'field-error' => $errors->has('usage_handling')])>{{ $errors->first('usage_handling') ?: '仅在更换为不同套餐时可选择重置为 0；保持原套餐仅修改到期时间时请保留继承。' }}</p>
                        </fieldset>
                    @endif
                    <div class="form-actions">
                        <button class="button button-primary" type="submit">{{ $assignment?->revoked_at ? '重新绑定套餐' : ($assignment ? '保存套餐绑定' : '绑定套餐') }}</button>
                    </div>
                </form>
            @endif
        </section>
        <aside class="panel guide-panel">
            <h2>当前绑定的套餐</h2>
            @if ($assignment)
                @if ($summary['weekly'])
                    <span @class(['badge', 'badge-active' => $summary['active'], 'badge-inactive' => ! $summary['active']])>{{ $summary['status'] }}</span>
                    @include('usage.weekly')
                @endif
                <dl class="detail-list">
                    <div><dt>分配状态</dt><dd>{{ $assignment->revoked_at ? '已撤销' : ($assignment->expires_at?->lte(now()) ? '已到期' : '已绑定') }}</dd></div>
                    <div><dt>绑定套餐</dt><dd>{{ $assignment->planName() }}@if (! $assignment->plan->is_active) <span class="badge badge-inactive">已停用</span>@endif</dd></div>
                    <div><dt>套餐访问组</dt><dd><x-access-group-summary :groups="$assignment->plan->accessGroups" /></dd></div>
                @unless ($summary['weekly'])
                        <div><dt>套餐额度</dt><dd class="tabular">{{ $assignment->plan->quota_gib === null ? '不限流量' : $assignment->plan->quota_gib.' GiB' }}</dd></div>
                @endunless
                    <div><dt>重置方式</dt><dd>{{ $assignment->resetMode()->label() }}{{ $assignment->resetMode() === \App\Enums\ResetMode::SiteDefault ? '（'.$effectiveResetMode->label().'）' : '' }}</dd></div>
                    @unless ($summary['weekly'])
                        <div><dt>下次重置日期</dt><dd class="tabular">{{ $assignment->next_reset_at?->setTimezone($settings->business_timezone)->format('Y-m-d') ?? ($assignment->revoked_at ? '已撤销' : ($effectiveResetMode === \App\Enums\ResetMode::Never ? '不自动重置' : '待首次检查')) }}@if ($assignment->next_reset_at?->isPast())<br><span class="muted">已到期，待检查</span>@endif</dd></div>
                    @endunless
                    <div><dt>上传（字节）</dt><dd class="tabular">{{ $summary['upload_bytes'] }}</dd></div>
                    <div><dt>下载（字节）</dt><dd class="tabular">{{ $summary['download_bytes'] }}</dd></div>
                    <div><dt>分配锚点（UTC）</dt><dd class="tabular">{{ $assignment->assigned_at->format('Y-m-d H:i') }}</dd></div>
                    <div><dt>到期时间（UTC）</dt><dd class="tabular">{{ $assignment->expires_at?->format('Y-m-d H:i') ?? '长期有效' }}</dd></div>
                </dl>
                @unless ($summary['weekly'])
                    <p class="field-hint">按 {{ $settings->business_timezone }} 的日期重置，每小时检查，实际清零可能稍晚；手动清零不移动分配日期锚点。</p>
                @endunless
                @if (! $assignment->revoked_at)
                    <details class="member-sensitive">
                        <summary>撤销分配</summary>
                        <p class="field-hint">撤销保留已用量、分配锚点和变更记录；重新绑定也不会自动清零。</p>
                        <form method="post" action="{{ route('members.assignment.revoke', ['member' => $member, ...$context]) }}">
                            @csrf
                            @method('delete')
                            <button class="button button-danger" type="submit">撤销当前分配</button>
                        </form>
                    </details>
                @endif
                <form class="form-stack" method="post" action="{{ route('members.assignment.usage.reset', ['member' => $member, ...$context]) }}">
                    @csrf
                    <h2>手动重置当前用量</h2>
                    @if ($summary['five_hour'] !== null)
                        <p class="field-hint">清零本周用量和 5 小时用量，结束当前窗口。历史记录、套餐和有效期保持不变。</p>
                    @else
                        <p class="field-hint">仅清零当前上传和下载，历史记录保留；绑定套餐、有效期、分配状态及日期锚点保持原值。</p>
                    @endif
                    <div class="field">
                        <label class="checkbox-label" for="confirm_reset">
                            <input id="confirm_reset" name="confirm_reset" type="checkbox" value="1" required aria-invalid="{{ $errors->has('confirm_reset') ? 'true' : 'false' }}" aria-describedby="confirm_reset-help">
                            {{ $summary['five_hour'] !== null ? '确认清零本周和 5 小时用量' : '确认清零该成员当前上传和下载用量' }}
                        </label>
                        <p id="confirm_reset-help" @class(['field-hint', 'field-error' => $errors->has('confirm_reset')])>{{ $errors->first('confirm_reset') ?: '重置前用量会留存为历史记录，此操作无法撤销。' }}</p>
                    </div>
                    <div class="form-actions"><button class="button button-danger" type="submit">重置当前用量</button></div>
                </form>
            @else
                <p class="page-note">尚未绑定套餐。选择启用套餐并保存即可为该成员开通权限。</p>
            @endif
            <ol class="guide-steps">
                <li><strong>实时绑定</strong><span class="muted">成员直接绑定所选套餐；修改套餐的额度、重置方式或访问组会实时同步到所有绑定成员。</span></li>
                <li><strong>用量处理</strong><span class="muted">延期与撤销默认保留已用量；更换套餐时可选择继承当期流量或重置为 0，也可在下方单独清零。</span></li>
                <li><strong>明确记录</strong><span class="muted">每次实际变更记录操作者、时间和修改前后的绑定状态。</span></li>
            </ol>
        </aside>
    </div>
@endsection
