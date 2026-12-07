<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateSiteResetSettingRequest;
use App\Models\SiteResetSetting;
use App\Models\SiteResetSettingOperation;
use App\Services\MemberAssignmentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class SiteResetSettingController extends Controller
{
    public function edit(): View
    {
        return view('settings.reset', ['setting' => SiteResetSetting::findOrFail(1)]);
    }

    public function update(UpdateSiteResetSettingRequest $request, MemberAssignmentService $assignments): RedirectResponse
    {
        DB::transaction(function () use ($request, $assignments): void {
            $setting = SiteResetSetting::lockForUpdate()->findOrFail(1);
            $before = $setting->only(['default_reset_mode', 'business_timezone']);
            $setting->fill($request->validated());

            if ($setting->isDirty()) {
                $timezoneChanged = $setting->isDirty('business_timezone');
                $setting->save();
                $assignments->reschedule($setting, $timezoneChanged);
                SiteResetSettingOperation::create([
                    'setting_id' => $setting->id,
                    'actor_id' => $request->user()->id,
                    'values_before' => $before,
                    'values_after' => $setting->only(['default_reset_mode', 'business_timezone']),
                ]);
            }
        }, 5);

        return redirect()->route('settings.reset.edit')->with('status', '站点重置设置已保存。');
    }
}
