<?php

namespace App\Services;

use App\Models\Node;
use App\Models\OutboundRuleSet;
use App\Models\SiteOutboundSetting;
use App\Models\User;
use App\NodeApi\OutboundRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OutboundRuleSets
{
    public function save(OutboundRuleSet $ruleSet, array $input): OutboundRuleSet
    {
        return DB::transaction(function () use ($ruleSet, $input): OutboundRuleSet {
            $this->lock();
            $current = $ruleSet->exists ? OutboundRuleSet::findOrFail($ruleSet->id) : $ruleSet;
            $data = Validator::validate($input, [
                'tag' => ['required', 'string', 'regex:'.OutboundRuleSet::TAG_PATTERN, Rule::unique('outbound_rule_sets')->ignore($current->id)],
                'url' => ['required', 'string', 'max:1024', 'url:https'],
                'is_active' => ['required', 'boolean'],
            ], [
                'tag.regex' => '标签须以小写字母或数字开头，最多 64 字符，可包含短横线和下划线。',
                'tag.unique' => '标签已存在。',
                'url.url' => '请填写 HTTPS 规则集地址。',
            ]);
            $url = parse_url($data['url']);
            if (isset($url['user']) || array_key_exists('fragment', $url)) {
                throw ValidationException::withMessages(['url' => '规则集地址不能包含用户名、密码或片段。']);
            }
            if ($current->exists && ($current->tag !== $data['tag'] || ($current->is_active && ! (bool) $data['is_active']))) {
                $this->ensureUnused($current->tag);
            }
            $current->fill($data)->save();

            return $current;
        }, 5);
    }

    public function remove(OutboundRuleSet $set): void
    {
        DB::transaction(function () use ($set): void {
            $this->lock();
            $current = OutboundRuleSet::findOrFail($set->id);
            $this->ensureUnused($current->tag);
            $current->delete();
        }, 5);
    }

    public function saveGlobal(User $actor, array $input): ?int
    {
        $data = Validator::validate($input, ['outbound_rules' => ['present', 'nullable', 'string', 'max:'.OutboundRules::MAX_LENGTH]]);
        $rules = OutboundRules::parse($data['outbound_rules']);

        return DB::transaction(function () use ($actor, $rules): ?int {
            $this->lock();
            $this->validateReferences($rules);
            $setting = SiteOutboundSetting::findOrFail(1);
            $before = $setting->outbound_rules;
            if ($before === $rules) {
                return null;
            }

            $setting->outbound_rules = $rules;
            $setting->save();

            return (int) DB::table('site_outbound_setting_operations')->insertGetId([
                'setting_id' => $setting->id,
                'actor_id' => $actor->id,
                'action' => 'updated',
                'values_before' => json_encode(['outbound_rules' => $before], JSON_THROW_ON_ERROR),
                'values_after' => json_encode(['outbound_rules' => $rules], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);
        }, 5);
    }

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
