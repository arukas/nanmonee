<?php

namespace App\Http\Middleware;

use App\Models\AdminMcpToken;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateAdminMcp
{
    public const TOKEN_ATTRIBUTE = 'admin_mcp_token';

    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(config('admin-mcp.enabled') === true, 404);
        abort_if(app()->isProduction() && ! $request->isSecure(), 403);

        $origins = $request->headers->all('origin');
        $allowed = Request::create(config('app.url'))->getSchemeAndHttpHost();
        abort_if($origins !== [] && $origins !== [$allowed], 403);

        $this->limit('admin-mcp:source:'.$request->ip(), 120);
        $plain = $request->bearerToken();
        $token = is_string($plain) && preg_match(AdminMcpToken::PATTERN, $plain) === 1
            ? AdminMcpToken::query()->with('user')
                ->where('token_hash', hash('sha256', $plain))
                ->whereNull('revoked_at')->where('expires_at', '>', now())->first()
            : null;
        $user = $token?->user;
        abort_unless(
            $user?->is_admin && $user->is_active && $user->auth_version === $token->auth_version && $token->permits([]),
            401,
            '',
            ['WWW-Authenticate' => 'Bearer realm="mcp", error="invalid_token"'],
        );

        $this->limit('admin-mcp:token:'.$token->id, 60);
        AdminMcpToken::query()->whereKey($token->id)->update(['last_used_at' => now()]);
        $request->attributes->set(self::TOKEN_ATTRIBUTE, $token);
        $previousGuard = Auth::getDefaultDriver();
        $guard = Auth::guard('admin-mcp');
        $guard->setUser($user);
        Auth::shouldUse('admin-mcp');

        try {
            $response = $next($request);
        } finally {
            $guard->forgetUser();
            Auth::shouldUse($previousGuard);
        }

        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    private function limit(string $key, int $maxAttempts): void
    {
        abort_if(RateLimiter::tooManyAttempts($key, $maxAttempts), 429, '', [
            'Retry-After' => (string) RateLimiter::availableIn($key),
        ]);

        RateLimiter::hit($key);
    }
}
