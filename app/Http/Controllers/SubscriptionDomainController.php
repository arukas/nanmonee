<?php

namespace App\Http\Controllers;

use App\Models\SiteResetSetting;
use App\Models\SiteResetSettingOperation;
use App\Subscriptions\SubscriptionDomains;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class SubscriptionDomainController extends Controller
{
    public function edit(Request $request): View
    {
        abort_unless($request->isSecure(), 400);

        return view('settings.subscription-domains', [
            'setting' => SiteResetSetting::findOrFail(1),
            'primary' => SubscriptionDomains::primary(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        abort_unless($request->isSecure(), 400);
        $data = $request->validate([
            'domains' => ['present', 'nullable', 'string', 'max:4096'],
            'prefer_backup' => ['sometimes', 'boolean'],
        ]);
        $domains = SubscriptionDomains::parse($data['domains']);
        $values = [
            'subscription_domains' => $domains ?: null,
            'prefer_subscription_domain' => $domains !== [] && $request->boolean('prefer_backup'),
        ];
        DB::transaction(function () use ($values, $request): void {
            $setting = SiteResetSetting::lockForUpdate()->findOrFail(1);
            $before = $setting->only(array_keys($values));
            $setting->forceFill($values);
            if (! $setting->isDirty()) {
                return;
            }
            $setting->save();
            SiteResetSettingOperation::create([
                'setting_id' => $setting->id, 'actor_id' => $request->user()->id,
                'values_before' => $before, 'values_after' => $values,
            ]);
        }, 5);

        return redirect()->route('settings.subscription-domains.edit')->with('status', '订阅域名已保存。');
    }
}
