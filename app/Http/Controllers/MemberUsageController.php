<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\MemberUsageService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MemberUsageController extends Controller
{
    public function index(Request $request, MemberUsageService $usage): View|RedirectResponse
    {
        return $request->user()->is_admin ? redirect()->route('members.index') : $this->show($request->user(), $usage);
    }

    public function show(User $member, MemberUsageService $usage): View
    {
        $summary = $usage->summary($member);

        return view('usage.show', [
            'member' => $member,
            'summary' => $summary,
            'assignment' => $summary['assignment'],
            'settings' => $summary['settings'],
            'usedBytes' => $summary['used_bytes'],
            'remainingBytes' => $summary['remaining_bytes'],
            'status' => $summary['status'],
            'description' => $summary['description'],
            'active' => $summary['active'],
            'isSelf' => $member->is(auth()->user()),
            'effectiveResetMode' => $summary['effective_reset_mode'],
            'resetDue' => $summary['reset_due'],
        ]);
    }
}
