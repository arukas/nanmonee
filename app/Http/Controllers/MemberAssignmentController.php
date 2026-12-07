<?php

namespace App\Http\Controllers;

use App\Http\Requests\ResetMemberUsageRequest;
use App\Http\Requests\SaveMemberAssignmentRequest;
use App\Models\Plan;
use App\Models\SiteResetSetting;
use App\Models\User;
use App\Services\MemberAssignmentService;
use App\Services\ResetCalendar;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MemberAssignmentController extends Controller
{
    public function edit(Request $request, User $member, ResetCalendar $calendar): View
    {
        $assignment = $member->assignment?->load('plan.accessGroups');
        $settings = SiteResetSetting::findOrFail(1);
        $plans = Plan::with('accessGroups')
            ->where('is_active', true)
            ->orderBy('name')
            ->orderBy('id')
            ->get();

        $selectablePlans = $plans;
        if ($assignment && ! $assignment->revoked_at && ! $assignment->plan->is_active) {
            $selectablePlans = $plans->prepend($assignment->plan);
        }

        return view('members.assignment', [
            'member' => $member,
            'assignment' => $assignment,
            'plans' => $plans,
            'selectablePlans' => $selectablePlans,
            'settings' => $settings,
            'effectiveResetMode' => $assignment ? $calendar->mode($assignment, $settings) : null,
            'currentUsedBytes' => $assignment ? $assignment->upload_bytes + $assignment->download_bytes : 0,
        ]);
    }

    public function update(SaveMemberAssignmentRequest $request, User $member, MemberAssignmentService $assignments): RedirectResponse
    {
        $result = $assignments->save($request->user(), $member, $request->validated());
        $status = match (true) {
            $result['switched'] && $result['usage_reset'] => '套餐已更换，当前计费周期已用流量已重置为 0，历史流量记录和分配日期锚点保留。',
            $result['switched'] => '套餐已更换，已继承当前计费周期流量记录。',
            default => '成员套餐绑定已保存，已用量保持不变。',
        };

        return redirect()->route('members.assignment.edit', $member)->with('status', $status);
    }

    public function revoke(Request $request, User $member, MemberAssignmentService $assignments): RedirectResponse
    {
        $assignments->revoke($request->user(), $member);

        return redirect()->route('members.assignment.edit', $member)->with('status', '分配已撤销，已用量及变更记录保留。');
    }

    public function resetUsage(ResetMemberUsageRequest $request, User $member, MemberAssignmentService $assignments): RedirectResponse
    {
        $assignments->resetUsage($request->user(), $member);

        return redirect()->route('members.assignment.edit', $member)->with('status', '当前上传和下载用量已清零，历史记录和分配日期锚点保留。');
    }
}
