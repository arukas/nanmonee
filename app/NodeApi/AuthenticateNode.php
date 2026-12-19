<?php

namespace App\NodeApi;

use App\Models\Node;
use App\Services\VpsAddressSync;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates the self-built node from request headers.
 *
 * The node ID and secret never travel in a URL, so they cannot leak through
 * access logs or proxy referrers. The protocol is read from the stored node,
 * never trusted from the request.
 */
class AuthenticateNode
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->isSecure(), 400);
        $get = $request->isMethod('GET');
        if (! $get && (! $request->isMethod('POST') || ! $request->isJson())) {
            abort(401);
        }
        if ($get && $request->getContent() !== '') {
            abort(401);
        }
        if (! $get) {
            json_decode($request->getContent(), true);
            abort_if(json_last_error() !== JSON_ERROR_NONE, 401);
        }
        abort_if($request->query->count() > 0, 401);

        $id = $request->header('X-Nanmonee-Node-Id');
        $authorization = $request->header('Authorization', '');
        if (! is_string($id) || ! preg_match('/\A[1-9][0-9]{0,18}\z/', $id) || (string) (int) $id !== $id
            || ! preg_match('/\ABearer ([0-9a-f]{64})\z/', $authorization, $matches)) {
            abort(401);
        }

        $token = $matches[1];
        $node = Node::with('vps')->find((int) $id);
        abort_unless($node?->api_key_hash && hash_equals($node->api_key_hash, hash('sha256', $token)), 401);
        abort_unless($node->is_active && $node->vps?->is_active, 403);
        $request->attributes->set('authenticated_node', $node);
        $seenAt = now();
        // Rate-limit by verified identity; failed authentication has its own IP budget.
        $response = app(ThrottleRequests::class)->handle($request, $next, 'node-api');

        if ($response->isSuccessful() || $response->getStatusCode() === 304) {
            $publicIp = VpsAddressSync::normalizePublicIp($request->ip());
            $nodeUpdate = ['last_seen_at' => $seenAt];
            if ($publicIp !== null) {
                $nodeUpdate['last_seen_ip'] = $publicIp;
            }

            // Do not let an older in-flight request revive or rewind communication metadata.
            $recorded = DB::transaction(
                static fn (): int => DB::table('nodes')->where('id', $node->id)
                    ->where('api_key_version', $node->api_key_version)->where('is_active', true)
                    ->where('protocol', $node->getRawOriginal('protocol'))
                    ->where(fn ($query) => $query->whereNull('last_seen_at')->orWhere('last_seen_at', '<', $seenAt))
                    ->update($nodeUpdate),
                5
            );

            if ($recorded > 0 && $publicIp !== null) {
                app(VpsAddressSync::class)->observe($node, $publicIp, $seenAt);
            }
        }

        return $response;
    }
}
