<?php

namespace App\Http\Controllers;

use App\Models\OutboundRuleSet;
use App\Services\OutboundRuleSets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class OutboundRuleSetController extends Controller
{
    public function index(): View
    {
        return view('rule-sets.index', ['sets' => OutboundRuleSet::orderBy('tag')->paginate(20)]);
    }

    public function create(): View
    {
        return view('rule-sets.form', ['set' => new OutboundRuleSet()]);
    }

    public function edit(OutboundRuleSet $ruleSet): View
    {
        return view('rule-sets.form', ['set' => $ruleSet]);
    }

    public function store(Request $request, OutboundRuleSets $sets): RedirectResponse
    {
        return $this->save($request, $sets, new OutboundRuleSet());
    }

    public function update(Request $request, OutboundRuleSets $sets, OutboundRuleSet $ruleSet): RedirectResponse
    {
        return $this->save($request, $sets, $ruleSet);
    }

    public function destroy(OutboundRuleSets $sets, OutboundRuleSet $ruleSet): RedirectResponse
    {
        DB::transaction(function () use ($sets, $ruleSet): void {
            $sets->lock();
            $current = OutboundRuleSet::findOrFail($ruleSet->id);
            $sets->ensureUnused($current->tag);
            $current->delete();
        }, 5);

        return redirect()->route('rule-sets.index')->with('status', '规则集已删除。');
    }

    private function save(Request $request, OutboundRuleSets $sets, OutboundRuleSet $ruleSet): RedirectResponse
    {
        DB::transaction(function () use ($request, $sets, $ruleSet): void {
            $sets->lock();
            $current = $ruleSet->exists ? OutboundRuleSet::findOrFail($ruleSet->id) : $ruleSet;
            $data = $request->validate([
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
            if ($current->exists && ($current->tag !== $data['tag'] || ($current->is_active && ! $request->boolean('is_active')))) {
                $sets->ensureUnused($current->tag);
            }
            $current->fill($data)->save();
        }, 5);

        return redirect()->route('rule-sets.index')->with('status', '规则集已保存。');
    }
}
