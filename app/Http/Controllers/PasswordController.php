<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdatePasswordRequest;
use App\Models\UserOperation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PasswordController extends Controller
{
    public function update(UpdatePasswordRequest $request): RedirectResponse
    {
        $user = $request->user();
        $authVersion = $user->auth_version;
        $password = Hash::make($request->validated('password'));
        DB::transaction(function () use ($user, $authVersion, $password): void {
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
        }, 5);
        $request->session()->put('auth_version', $authVersion + 1);
        $request->session()->regenerate();

        return redirect()->route('home')->with('status', '密码已修改，其他设备需要重新登录。');
    }
}
