@extends('layouts.app')
@section('title', '站点重置设置')
@section('description', '设置跟随站点默认时采用的重置方式，以及业务日期使用的时区。')

@section('content')
    <div class="content-grid">
        <section class="panel form-panel">
            <h2>默认规则</h2>
            <form class="form-stack" method="post" action="{{ route('settings.reset.update') }}">
                @csrf
                @method('put')
                <div class="field">
                    <label for="default_reset_mode">站点默认重置方式</label>
                    <select id="default_reset_mode" name="default_reset_mode" required aria-invalid="{{ $errors->has('default_reset_mode') ? 'true' : 'false' }}" aria-describedby="default_reset_mode-help">
                        @foreach (\App\Enums\ResetMode::cases() as $mode)
                            @continue($mode === \App\Enums\ResetMode::SiteDefault)
                            <option value="{{ $mode->value }}" @selected(old('default_reset_mode', $setting->default_reset_mode->value) === $mode->value)>{{ $mode->label() }}</option>
                        @endforeach
                    </select>
                    <p id="default_reset_mode-help" @class(['field-hint', 'field-error' => $errors->has('default_reset_mode')])>{{ $errors->first('default_reset_mode') ?: '选择一种具体规则，作为「跟随站点默认」的实际重置方式。' }}</p>
                </div>
                <div class="field">
                    <label for="business_timezone">业务时区</label>
                    <select id="business_timezone" name="business_timezone" required aria-invalid="{{ $errors->has('business_timezone') ? 'true' : 'false' }}" aria-describedby="business_timezone-help">
                        @foreach (\DateTimeZone::listIdentifiers() as $timezone)
                            <option value="{{ $timezone }}" @selected(old('business_timezone', $setting->business_timezone) === $timezone)>{{ $timezone }}</option>
                        @endforeach
                    </select>
                    <p id="business_timezone-help" @class(['field-hint', 'field-error' => $errors->has('business_timezone')])>{{ $errors->first('business_timezone') ?: '月初、年初和分配日期均按这个时区解释；默认使用 Asia/Singapore。' }}</p>
                </div>
                <div class="form-actions"><button class="button button-primary" type="submit">保存设置</button></div>
            </form>
        </section>
        <aside class="panel guide-panel">
            <p class="eyebrow">站点规则</p>
            <h2>清楚定义周期边界</h2>
            <ol class="guide-steps">
                <li><strong>明确默认</strong><span class="muted">套餐选择「跟随站点默认」时，使用这里指定的具体重置方式。</span></li>
                <li><strong>保留用量</strong><span class="muted">保存设置不会清零已用流量；手动清零属于独立操作。</span></li>
                <li><strong>记录调整</strong><span class="muted">默认规则和时区的变更均保留操作者、时间及修改前后的值。</span></li>
            </ol>
        </aside>
    </div>
@endsection
