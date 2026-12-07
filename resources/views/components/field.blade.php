@props(['name', 'label', 'type' => 'text', 'value' => null, 'hint' => null, 'details' => null, 'reveal' => false])
@php($fieldValue = old($name, $value))
@php($hasHint = $hint || $errors->has($name))
@php($describedBy = trim(($hasHint ? $name.'-help ' : '').($details ? $name.'-details' : '')))

<div class="field">
    <label for="{{ $name }}">{{ $label }}</label>
    <div @class(['field-control', 'has-toggle' => $reveal]) @if ($reveal) data-password-field @endif>
        <input
            id="{{ $name }}"
            name="{{ $name }}"
            type="{{ $type }}"
            @if ($type !== 'password') value="{{ is_scalar($fieldValue) ? $fieldValue : '' }}" @endif
            aria-invalid="{{ $errors->has($name) ? 'true' : 'false' }}"
            @if ($describedBy !== '') aria-describedby="{{ $describedBy }}" @endif
            {{ $attributes }}
        >
        @if ($reveal)
            <button class="password-toggle" type="button" data-password-toggle aria-controls="{{ $name }}" aria-label="显示密码" aria-pressed="false" title="显示密码">
                <svg class="password-toggle-show" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M2.2 12S5.7 5.8 12 5.8 21.8 12 21.8 12 18.3 18.2 12 18.2 2.2 12 2.2 12Z"/><circle cx="12" cy="12" r="3.2"/></svg>
                <svg class="password-toggle-hide" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M2.2 12S5.7 5.8 12 5.8 21.8 12 21.8 12 18.3 18.2 12 18.2 2.2 12 2.2 12Z"/><circle cx="12" cy="12" r="3.2"/><path d="m3.6 3.6 16.8 16.8"/></svg>
            </button>
        @endif
    </div>
    @if ($hasHint)
        <p id="{{ $name }}-help" @class(['field-hint', 'field-error' => $errors->has($name)])>{{ $errors->first($name) ?: $hint }}</p>
    @endif
    @if ($details)
        <details class="field-details">
            <summary>详细说明</summary>
            <p id="{{ $name }}-details" class="muted">{{ $details }}</p>
        </details>
    @endif
</div>
