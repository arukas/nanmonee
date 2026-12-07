<?php

namespace App\NodeApi;

use App\Models\Vps;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates the root-side updater that runs on a VPS.
 *
 * The updater is deliberately not a node: it holds its own per-VPS token, so a
 * compromised node key cannot trigger a binary replacement and a compromised
 * updater cannot speak as any node. The request is still HTTPS-only, JSON-only
 * and query-string free for the same log-leak reasons as the node API.
 */
class AuthenticateVpsUpdater
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->isSecure(), 400);
        if (! $request->isMethod('POST') || ! $request->isJson()) {
            abort(401);
        }
        json_decode($request->getContent(), true);
        abort_if(json_last_error() !== JSON_ERROR_NONE, 401);
        abort_if($request->query->count() > 0, 401);

        $id = $request->header('X-Nanmonee-Vps-Id');
        $authorization = $request->header('Authorization', '');
        if (! is_string($id) || ! preg_match('/\A[1-9][0-9]{0,18}\z/', $id) || (string) (int) $id !== $id
            || ! preg_match('/\ABearer ([0-9a-f]{64})\z/', $authorization, $matches)) {
            abort(401);
        }

        $token = $matches[1];
        $hash = Vps::query()->whereKey((int) $id)->value('updater_token_hash');
        abort_unless(is_string($hash) && hash_equals($hash, hash('sha256', $token)), 401);

        $request->attributes->set('authenticated_vps_id', (int) $id);

        return app(ThrottleRequests::class)->handle($request, $next, 'vps-updater-api');
    }
}
