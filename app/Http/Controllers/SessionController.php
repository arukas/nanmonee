<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SessionController extends Controller
{
    public function store(LoginRequest $request): RedirectResponse
    {
        $credentials = $request->validated();
        $credentials['username'] = Str::lower($credentials['username']);
        $credentials['is_active'] = true;

        if (
            strlen($credentials['password']) > 72
            || str_contains($credentials['password'], "\0")
            || !Auth::attempt($credentials)
        ) {
            throw ValidationException::withMessages(['username' => '账号或密码不正确，或账号已停用。']);
        }

        $request->session()->regenerate();
        $request->session()->put('auth_version', $request->user()->auth_version);

        return redirect()->intended(route('home'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
