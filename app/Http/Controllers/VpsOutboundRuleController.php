<?php

namespace App\Http\Controllers;

use App\Models\SiteOutboundSetting;
use App\Services\OutboundRuleSets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class VpsOutboundRuleController extends Controller
{
    public function edit(): View
    {
        return view('vps.outbound-rules', ['rules' => SiteOutboundSetting::findOrFail(1)->outbound_rules]);
    }

    public function update(Request $request, OutboundRuleSets $sets): RedirectResponse
    {
        $sets->saveGlobal($request->user(), $request->all());

        return redirect()->route('vps.outbound-rules.edit')->with('status', '全局出站规则已保存，节点成功同步后生效。');
    }
}
