<div class="field">
    <label for="outbound-rules">{{ $label }}</label>
    <textarea id="outbound-rules" name="outbound_rules" class="subscription-template" spellcheck="false" autocomplete="off" autocapitalize="off" maxlength="{{ \App\NodeApi\OutboundRules::MAX_LENGTH }}" aria-invalid="{{ $errors->has('outbound_rules') ? 'true' : 'false' }}" aria-describedby="outbound-rules-help">{{ is_string(old('outbound_rules')) ? old('outbound_rules') : json_encode($rules, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</textarea>
    <p id="outbound-rules-help" @class(['field-hint', 'field-error' => $errors->has('outbound_rules')])>{{ $errors->first('outbound_rules') ?: ($hint ?? '支持按目的端口、域名、域名后缀、关键词、正则、ip_cidr、network 与 protocol（如 bittorrent，需 Agent 0.17.0+）拒绝。留空或填写 [] 清除。') }}</p>
    <p class="field-hint">示例 <code>{{ $example }}</code></p>
    @php($enabledRuleSets = \App\Models\OutboundRuleSet::where('is_active', true)->orderBy('tag')->pluck('tag'))
    <p class="field-hint"><a class="table-action" href="{{ route('rule-sets.index') }}">规则集管理</a>。使用 <code>"rule_set": "标签"</code> 或标签数组引用已启用规则集，需 Agent 0.18.0+。</p>
    @if ($enabledRuleSets->isNotEmpty())
        <p class="field-hint">可用标签 {{ $enabledRuleSets->implode('、') }}</p>
    @endif
</div>
