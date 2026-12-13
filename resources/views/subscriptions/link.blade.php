<div class="form-stack subscription-link" data-subscription-link>
    <div class="field">
        <label class="sr-only" for="link-{{ $key }}">{{ $label }}链接</label>
        <input id="link-{{ $key }}" class="subscription-url" type="password" value="{{ $url }}" readonly autocomplete="off" spellcheck="false" aria-describedby="link-{{ $key }}-status">
        <p id="link-{{ $key }}-status" class="field-hint" role="status" aria-live="polite">链接包含个人令牌，请勿分享或公开截图。</p>
    </div>
    <div class="form-actions">
        <button class="button button-primary" type="button" data-copy-link disabled aria-label="复制链接：{{ $label }}">复制链接</button>
        <button class="button button-secondary" type="button" data-reveal-link disabled aria-controls="link-{{ $key }}" aria-pressed="false">显示链接</button>
        @if ($key !== 'auto')
            <a class="button button-secondary" href="{{ $url }}" rel="noreferrer" download>下载配置</a>
        @endif
    </div>
</div>
