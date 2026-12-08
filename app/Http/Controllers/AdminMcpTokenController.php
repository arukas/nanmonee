<?php

namespace App\Http\Controllers;

use App\Models\AdminMcpCall;
use App\Models\AdminMcpToken;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminMcpTokenController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless(config('admin-mcp.enabled') === true, 404);

        $tokens = AdminMcpToken::query()->where('user_id', $request->user()->id)->latest('id')->paginate(20);

        return response()->view('settings.admin-mcp', ['tokens' => $tokens])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): Response
    {
        abort_unless(config('admin-mcp.enabled') === true, 404);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'days' => ['required', 'integer', Rule::in(AdminMcpToken::LIFETIMES)],
            'scopes' => ['sometimes', 'array', 'list'],
            'scopes.*' => ['required', 'string', 'distinct', Rule::in(array_keys(AdminMcpToken::SCOPES))],
        ]);
        $scopes = array_values(array_unique([AdminMcpToken::QUERY, ...($data['scopes'] ?? [])]));
        if (in_array(AdminMcpToken::OPERATIONS, $scopes, true) && ! in_array(AdminMcpToken::MANAGE, $scopes, true)) {
            throw ValidationException::withMessages(['scopes' => '基础设施运维须同时选择管理权限。']);
        }

        $plain = AdminMcpToken::PREFIX.bin2hex(random_bytes(32));
        $token = DB::transaction(function () use ($request, $plain, $data, $scopes): AdminMcpToken {
            $user = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($user->is_active && $user->is_admin && $user->auth_version === $request->user()->auth_version, 403);

            $token = AdminMcpToken::forceCreate([
                'user_id' => $user->id,
                'name' => $data['name'],
                'prefix' => substr($plain, 0, 15),
                'token_hash' => hash('sha256', $plain),
                'scopes' => $scopes,
                'auth_version' => $user->auth_version,
                'expires_at' => now()->addDays((int) $data['days']),
            ]);
            AdminMcpCall::record($token, 'token_issue', 'ok', (string) $token->id);

            return $token;
        });

        return response()->view('settings.admin-mcp-issued', [
            'token' => $token,
            'plain' => $plain,
            'endpoint' => rtrim(config('app.url'), '/').'/mcp/admin',
        ])->header('Cache-Control', 'no-store, private')->header('Referrer-Policy', 'no-referrer');
    }

    public function renew(Request $request, string $token): RedirectResponse
    {
        abort_unless(config('admin-mcp.enabled') === true, 404);
        $data = $request->validate([
            'renew_days' => ['required', 'integer', Rule::in(AdminMcpToken::LIFETIMES)],
            'expected_expiry' => ['required', 'integer'],
        ]);

        DB::transaction(function () use ($request, $token, $data): void {
            $owner = User::query()->lockForUpdate()->findOrFail($request->user()->id);
            abort_unless($owner->is_active && $owner->is_admin && $owner->auth_version === $request->user()->auth_version, 403);
            $current = $this->ownedTokenForUpdate($owner, $token);
            if (! $current->canRenew($owner) || $current->expires_at->timestamp !== (int) $data['expected_expiry']) {
                throw ValidationException::withMessages(['renew_days' => 'Token 状态或到期时间已变化，请刷新后查看可续期的 Token。']);
            }

            $base = $current->expires_at->max(now());
            $current->forceFill(['expires_at' => $base->addDays((int) $data['renew_days'])])->save();
            AdminMcpCall::record($current, 'token_renew', 'ok', (string) $current->id);
        }, 5);

        return redirect()->route('settings.mcp.index')->with('status', 'MCP Token 已续期。');
    }

    private function ownedTokenForUpdate(User $owner, string $token): AdminMcpToken
    {
        $id = filter_var($token, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        abort_if($id === false, 404);

        return AdminMcpToken::query()->where('user_id', $owner->id)->lockForUpdate()->findOrFail($id);
    }

    public function destroy(Request $request, string $token): RedirectResponse
    {
        abort_unless(config('admin-mcp.enabled') === true, 404);
        DB::transaction(function () use ($request, $token): void {
            $token = $this->ownedTokenForUpdate($request->user(), $token);
            if ($token->revoked_at === null) {
                $token->forceFill(['revoked_at' => now()])->save();
                AdminMcpCall::record($token, 'token_revoke', 'ok', (string) $token->id);
            }
        });

        return redirect()->route('settings.mcp.index')->with('status', 'MCP Token 已撤销。');
    }
}
