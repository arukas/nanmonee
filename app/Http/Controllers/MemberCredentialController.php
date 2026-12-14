<?php

namespace App\Http\Controllers;

use App\Http\Requests\RotateMemberCredentialRequest;
use App\Models\User;
use App\Services\MemberCredentialService;
use App\View\Components\MemberNavigation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MemberCredentialController extends Controller
{
    public function show(User $member): Response
    {
        return response()->view('members.credentials', ['member' => $member, 'credential' => $member->credential])
            ->header('Cache-Control', 'no-store, private');
    }

    public function showTokens(Request $request, User $member, MemberCredentialService $credentials): Response
    {
        abort_unless($request->isSecure(), 400);
        $credential = $credentials->forTokenExport($member);

        return response()->view('members.credentials', [
            'member' => $member,
            'credential' => $credential,
            'subscriptionToken' => $credential->subscription_token,
        ])->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    public function store(Request $request, User $member, MemberCredentialService $credentials): RedirectResponse
    {
        $credentials->create($request->user(), $member);

        return redirect()->route('members.credentials.show', ['member' => $member, ...MemberNavigation::context($request)])->with('status', '成员访问凭证已准备。已有凭证保持不变。');
    }

    public function rotate(RotateMemberCredentialRequest $request, User $member, MemberCredentialService $credentials): RedirectResponse
    {
        $credentials->rotate($request->user(), $member, (int) $request->validated('subscription_version'), (int) $request->validated('connection_version'));

        return redirect()->route('members.credentials.show', ['member' => $member, ...MemberNavigation::context($request)])->with('status', '订阅令牌和连接凭证已重置。旧链接立即失效，节点同步后撤销旧连接身份。成员需使用新链接重新导入订阅。');
    }
}
