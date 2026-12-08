<details class="panel subscription-section" @if ($errors->any() || $credential->subscription_formats === []) open @endif>
    <summary>订阅开关与 age 公钥</summary>
    <form class="form-stack" method="post" action="{{ route('subscription.settings') }}" data-age-settings>
        @csrf
        @method('put')
        <input type="hidden" name="settings_version" value="{{ $credential->settings_version }}">
        <fieldset class="form-stack">
            <legend>允许下载的订阅</legend>
            @foreach ($credential::FORMAT_LABELS as $value => $label)
                <label class="checkbox-label">
                    <input type="checkbox" name="formats[]" value="{{ $value }}" @checked($credential->allowsFormat($value))>
                    <span>{{ $label }}</span>
                </label>
            @endforeach
        </fieldset>
        <div class="field">
            <label for="substore_mode">Sub-Store 节点列表格式</label>
            <select id="substore_mode" name="substore_mode">
                <option value="plain" @selected(! $credential->substore_encrypted)>明文 YAML</option>
                <option value="age" @selected($credential->substore_encrypted)>age 加密 YAML</option>
            </select>
            <p class="field-hint">切换格式后请重新复制 Sub-Store 链接。</p>
        </div>
        <x-field name="age_public_key" label="age 公钥（每人一把）" :value="$credential->age_public_key" placeholder="age1…" maxlength="62" spellcheck="false" autocomplete="off" hint="可粘贴自己的 X25519 公钥，或在本设备生成。更换公钥后，客户端须使用配对的新私钥。" />
        <div class="form-actions">
            <button type="button" class="button button-secondary" data-generate-age hidden>在本设备生成密钥对</button>
            <button type="submit" class="button button-primary">保存订阅设置</button>
        </div>
        <p class="field-hint" role="status" data-age-status>{{ $errors->first('settings_version') ?: $errors->first('formats') ?: $errors->first('substore_mode') }}</p>
    </form>
    <dialog class="panel age-key-dialog" aria-labelledby="age-key-title" data-age-dialog>
        <h2 id="age-key-title">保存你的 age 私钥</h2>
        <p>仅本次显示。复制到客户端并妥善保管，关闭后只能换绑新密钥。</p>
        <div class="field">
            <label for="age-secret-output">私钥</label>
            <textarea id="age-secret-output" readonly autocomplete="off" spellcheck="false" rows="3"></textarea>
        </div>
        <p class="field-hint" role="status" data-age-copy-status></p>
        <div class="form-actions">
            <button class="button button-secondary" type="button" data-copy-age>复制私钥</button>
            <button class="button button-primary" type="button" data-use-age>已保存，使用配对公钥</button>
            <button class="button button-secondary" type="button" data-cancel-age>取消</button>
        </div>
    </dialog>
</details>
