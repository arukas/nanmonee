<?php

namespace App\Http\Controllers;

use App\Http\Requests\ResetMemberPasswordRequest;
use App\Http\Requests\StoreMemberRequest;
use App\Http\Requests\UpdateMemberStatusRequest;
use App\Models\SiteResetSetting;
use App\Models\User;
use App\Services\MemberCredentialService;
use App\Services\MemberManagement;
use App\Services\MemberUsageService;
use App\View\Components\MemberNavigation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MemberController extends Controller
{
    public function index(Request $request, MemberManagement $management): View
    {
        $filters = $request->validate(['q' => MemberManagement::SEARCH_RULES]);
        $query = $filters['q'] ?? '';
        $members = $management->search($query)->paginate(15, page: MemberNavigation::context($request)['page'] ?? 1)->appends($filters);
        $businessTimezone = SiteResetSetting::findOrFail(1)->business_timezone;

        return view('members.index', compact('members', 'query', 'businessTimezone'));
    }

    public function store(StoreMemberRequest $request, MemberCredentialService $credentials, MemberManagement $members): RedirectResponse
    {
        $member = $members->create($request->user(), $request->validated(), $credentials);

        return redirect()->route('members.edit', ['member' => $member, ...MemberNavigation::context($request)])->with('status', '账号已配发。请将账号和初始密码交给成员；成员可以继续使用，也可以自行修改。');
    }

    public function edit(User $member, MemberUsageService $usage): View
    {
        $summary = $usage->summary($member);

        return view('members.edit', [
            'member' => $member,
            'summary' => $summary,
            'assignment' => $summary['assignment'],
            'hasCredential' => $member->credential()->exists(),
        ]);
    }

    public function updateStatus(UpdateMemberStatusRequest $request, User $member, MemberManagement $members): RedirectResponse
    {
        $members->setActive($request->user(), $member, $request->boolean('is_active'));

        return redirect()->route('members.edit', ['member' => $member, ...MemberNavigation::context($request)])->with('status', $member->is_active ? '账号已启用，成员需要重新登录。' : '账号已停用，已有登录已失效。');
    }

    public function resetPassword(ResetMemberPasswordRequest $request, User $member, MemberManagement $members): RedirectResponse
    {
        $members->resetPassword($request->user(), $member, $request->validated('password'));

        return redirect()->route('members.edit', ['member' => $member, ...MemberNavigation::context($request)])->with('status', '初始密码已重置，已有登录已失效。成员可以继续使用新密码，也可以自行修改。');
    }
}
