<?php

namespace App\Services;

use App\Models\Node;
use App\Models\OutboundRuleSet;
use App\Models\SiteOutboundSetting;
use App\NodeApi\OutboundRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OutboundRuleSets
{
    public function lock(): void
    {
        DB::table('site_outbound_settings')->where('id', 1)->update(['id' => DB::raw('id')]);
    }

    public function enabled(array $tags): array
    {
        return OutboundRuleSet::where('is_active', true)->whereIn('tag', $tags)->orderBy('tag')
            ->get(['tag', 'url'])->map(fn (OutboundRuleSet $set): array => [
                'type' => 'remote',
                'tag' => $set->tag,
                'format' => 'binary',
                'url' => $set->url,
            ])->all();
    }

    public function validateReferences(array $rules): void
    {
        $tags = OutboundRules::ruleSetTags($rules);
        if ($tags === []) {
            return;
        }
        $missing = array_diff($tags, array_column($this->enabled($tags), 'tag'));
        if ($missing !== []) {
            throw ValidationException::withMessages(['outbound_rules' => '请先启用这些规则集：'.implode('、', $missing)]);
        }
    }

    public function ensureUnused(string $tag): void
    {
        $global = SiteOutboundSetting::findOrFail(1)->outbound_rules;
        if (in_array($tag, OutboundRules::ruleSetTags($global), true)) {
            throw ValidationException::withMessages(['rule_set' => '该规则集正在被全局出站规则使用，请先移除引用。']);
        }
        foreach (Node::whereNotNull('outbound_rules')->select(['id', 'name', 'outbound_rules'])->lazyById() as $node) {
            if (in_array($tag, OutboundRules::ruleSetTags($node->outbound_rules), true)) {
                throw ValidationException::withMessages(['rule_set' => "该规则集正在被节点「{$node->name}」使用，请先移除引用。"]);
            }
        }
    }
}
