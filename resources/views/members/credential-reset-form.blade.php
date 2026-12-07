<form class="form-stack" method="post" action="{{ $action }}">
    @csrf
    @method('put')
    <input type="hidden" name="subscription_version" value="{{ $credential->subscription_version }}">
    <input type="hidden" name="connection_version" value="{{ $credential->connection_version }}">
    @if ($versionError = $errors->first('version') ?: $errors->first('subscription_version') ?: $errors->first('connection_version'))
        <p class="field-error" role="alert">{{ $versionError }}</p>
    @endif
    <div class="field">
        <label class="checkbox-label" for="confirm-credential-reset">
            <input id="confirm-credential-reset" type="checkbox" name="confirm_rotation" value="1" required aria-invalid="{{ $errors->has('confirm_rotation') ? 'true' : 'false' }}" aria-describedby="confirm-credential-reset-help">
            <span>确认同时更换订阅令牌和连接凭证。</span>
        </label>
        <p id="confirm-credential-reset-help" class="field-hint">{{ $errors->first('confirm_rotation') ?: '旧链接立即失效，节点同步后撤销旧连接身份。请使用新链接重新导入订阅。' }}</p>
    </div>
    <div class="form-actions"><button class="button button-danger" type="submit">重置订阅及连接凭证</button></div>
</form>
