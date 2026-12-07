<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdatePasswordRequest;
use App\Models\AdminMcpCall;
use App\Models\AdminMcpToken;
use App\Models\User;
use App\Models\UserOperation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PasswordController extends Controller
{
    public function edit(Request $request): View
    {
        $id = $request->query('mcp_call');
        if ($id !== null) {
            abort_unless(is_string($id) && Str::isUuid($id), 404);
            $this->pendingCall($request->user(), $id);
        }

        return view('auth.password', ['mcpCall' => $id]);
    }

    public function update(UpdatePasswordRequest $request): RedirectResponse
    {
        $user = $request->user();
        $authVersion = $user->auth_version;
        $password = Hash::make($request->validated('password'));
        $callId = $request->validated('mcp_call');
        DB::transaction(function () use ($user, $authVersion, $password, $callId): void {
            $call = $callId === null ? null : $this->pendingCall($user, $callId, lock: true);
            $before = UserOperation::snapshot($user);
            $updated = $user->newQuery()
                ->whereKey($user->getKey())
                ->where('auth_version', $authVersion)
                ->increment('auth_version', 1, [
                    'password' => $password,
                    'must_change_password' => false,
                    'remember_token' => Str::random(60),
                ]);

            if ($updated !== 1) {
                throw ValidationException::withMessages(['current_password' => '账号状态已改变，请重新登录后再试。']);
            }
            UserOperation::record($user->refresh(), $user, 'password_changed', $before);
            $call?->forceFill(['result' => ['status' => 'completed', 'completed_at' => now()->toIso8601String()]])->save();
        }, 5);
        $request->session()->put('auth_version', $authVersion + 1);
        $request->session()->regenerate();

        return redirect()->route('home')->with('status', '密码已修改，其他设备需要重新登录。');
    }

    private function pendingCall(User $user, string $id, bool $lock = false): AdminMcpCall
    {
        abort_unless(config('admin-mcp.enabled') === true && $user->is_admin && $user->is_active, 404);
        $call = AdminMcpCall::query()->where('actor_id', $user->id)
            ->where('tool', 'account_password_change_request')->where('result_code', 'ok')
            ->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($id);
        abort_unless(($call->result['status'] ?? null) === 'awaiting_web' && now()->lt($call->result['expires_at']), 404);
        abort_unless(AdminMcpToken::query()->whereKey($call->admin_mcp_token_id)
            ->where('user_id', $user->id)->where('auth_version', $user->auth_version)
            ->whereNull('revoked_at')->where('expires_at', '>', now())->exists(), 404);

        return $call;
    }
}
