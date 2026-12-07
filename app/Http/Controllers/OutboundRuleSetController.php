<?php

namespace App\Http\Controllers;

use App\Models\OutboundRuleSet;
use App\Services\OutboundRuleSets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
        $sets->remove($ruleSet);

        return redirect()->route('rule-sets.index')->with('status', '规则集已删除。');
    }

    private function save(Request $request, OutboundRuleSets $sets, OutboundRuleSet $ruleSet): RedirectResponse
    {
        $sets->save($ruleSet, $request->all());

        return redirect()->route('rule-sets.index')->with('status', '规则集已保存。');
    }
}
