<?php

namespace App\Http\Controllers;

use App\Models\SiteOutboundSetting;
use App\NodeApi\OutboundRules;
use App\Services\OutboundRuleSets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class VpsOutboundRuleController extends Controller
{
    public function edit(): View
    {
        return view('vps.outbound-rules', ['rules' => SiteOutboundSetting::findOrFail(1)->outbound_rules]);
    }

    public function update(Request $request, OutboundRuleSets $sets): RedirectResponse
    {
        $data = $request->validate(['outbound_rules' => ['present', 'nullable', 'string', 'max:'.OutboundRules::MAX_LENGTH]]);
        $rules = OutboundRules::parse($data['outbound_rules']);

        DB::transaction(function () use ($request, $rules, $sets): void {
            $sets->lock();
            $sets->validateReferences($rules);
            $setting = SiteOutboundSetting::findOrFail(1);
            $before = $setting->outbound_rules;
            if ($before !== $rules) {
                $setting->outbound_rules = $rules;
                $setting->save();
                DB::table('site_outbound_setting_operations')->insert([
                    'setting_id' => $setting->id,
                    'actor_id' => $request->user()->id,
                    'action' => 'updated',
                    'values_before' => json_encode(['outbound_rules' => $before], JSON_THROW_ON_ERROR),
                    'values_after' => json_encode(['outbound_rules' => $rules], JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                ]);
            }
        }, 5);

        return redirect()->route('vps.outbound-rules.edit')->with('status', '全局出站规则已保存，节点成功同步后生效。');
    }
}
