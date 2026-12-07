<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateSiteResetSettingRequest;
use App\Models\SiteResetSetting;
use App\Services\SiteResetSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class SiteResetSettingController extends Controller
{
    public function edit(): View
    {
        return view('settings.reset', ['setting' => SiteResetSetting::findOrFail(1)]);
    }

    public function update(UpdateSiteResetSettingRequest $request, SiteResetSettings $settings): RedirectResponse
    {
        $settings->update($request->user(), $request->validated());

        return redirect()->route('settings.reset.edit')->with('status', '站点重置设置已保存。');
    }
}
