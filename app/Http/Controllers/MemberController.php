<?php

namespace App\Http\Controllers;

use App\Http\Requests\ResetMemberPasswordRequest;
use App\Http\Requests\StoreMemberRequest;
use App\Http\Requests\UpdateMemberStatusRequest;
use App\Models\SiteResetSetting;
use App\Models\User;
use App\Models\UserOperation;
use App\Services\MemberCredentialService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

class MemberController extends Controller
{
    public function index(Request $request): View
    {
        $filters = $request->validate(['q' => ['nullable', 'string', 'max:50']]);
        $query = $filters['q'] ?? '';

        $members = User::query()
            ->with('assignment.plan')
            ->where('is_admin', false)
            ->when($query !== '', fn ($builder) => $builder->where(fn ($builder) => $builder
                ->whereLike('username', '%'.$query.'%')
                ->orWhereLike('name', '%'.$query.'%')))
            ->latest('id')
            ->paginate(15)
            ->withQueryString();
        $businessTimezone = SiteResetSetting::findOrFail(1)->business_timezone;

        return view('members.index', compact('members', 'query', 'businessTimezone'));
    }

    public function store(StoreMemberRequest $request, MemberCredentialService $credentials): RedirectResponse
    {
        $data = $request->validated();
        $data['password'] = Hash::make($data['password']);
        $member = DB::transaction(function () use ($request, $data, $credentials): User {
            $member = User::create($data);
            $credentials->create($request->user(), $member);
            UserOperation::record($member->refresh(), $request->user(), 'created', null);

            return $member;
        }, 5);

        return redirect()->route('members.edit', $member)->with('status', '账号已配发。请将账号和初始密码交给成员；成员可以继续使用，也可以自行修改。');
    }

    public function edit(User $member): View
    {
        return view('members.edit', compact('member'));
    }

    public function updateStatus(UpdateMemberStatusRequest $request, User $member): RedirectResponse
    {
        DB::transaction(function () use ($request, $member): void {
            DB::table('users')->where('id', $member->id)->update(['id' => DB::raw('id')]);
            $member->refresh();
            $before = UserOperation::snapshot($member);
            // Re-enabling an account must not revive sessions issued before it was disabled.
            $member->increment('auth_version', 1, ['is_active' => $request->boolean('is_active')]);
            UserOperation::record($member->refresh(), $request->user(), $member->is_active ? 'enabled' : 'disabled', $before);
        }, 5);

        return back()->with('status', $member->is_active ? '账号已启用，成员需要重新登录。' : '账号已停用，已有登录已失效。');
    }

    public function resetPassword(ResetMemberPasswordRequest $request, User $member): RedirectResponse
    {
        $password = Hash::make($request->validated('password'));
        DB::transaction(function () use ($request, $member, $password): void {
            DB::table('users')->where('id', $member->id)->update(['id' => DB::raw('id')]);
            $member->refresh();
            $before = UserOperation::snapshot($member);
            $member->increment('auth_version', 1, [
                'password' => $password,
                'must_change_password' => true,
                'remember_token' => Str::random(60),
            ]);
            UserOperation::record($member->refresh(), $request->user(), 'password_reset', $before);
        }, 5);

        return back()->with('status', '初始密码已重置，已有登录已失效。成员可以继续使用新密码，也可以自行修改。');
    }
}
