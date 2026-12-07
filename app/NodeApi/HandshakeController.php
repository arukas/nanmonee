<?php

namespace App\NodeApi;

use App\Enums\NodeProtocol;
use App\Models\Node;
use App\NodeApi\BootstrapConfig as GoBootstrapConfig;
use App\Services\VpsUnlock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HandshakeController
{
    // First self-built build with the TUIC session-registry fix; older agents
    // would accept a handshake and then fail to close revoked QUIC sessions.
    private const string MINIMUM_TUIC_VERSION = '0.7.0';

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($request->input('report_protocol') === 'nanmonee-traffic-v1', 409);
        abort_unless($request->input('access_protocol') === 'nanmonee-access-v1', 409);

        $node = $request->attributes->get('authenticated_node');
        $protocol = NodeProtocol::tryFrom((string) $node->getRawOriginal('protocol'));
        abort_unless($protocol, 409);

        // Only the self-built agent exists now; it must identify its backend.
        $backendProtocol = GoBootstrapConfig::BACKEND_PROTOCOL;
        abort_unless($request->input('node_backend_protocol') === $backendProtocol, 409);
        $authorization = ['protocol' => 'nanmonee-access-v1', 'node_backend_protocol' => $backendProtocol];

        foreach ($this->capabilities() as $field => [$requiredFor, $value]) {
            if ($protocol === $requiredFor) {
                abort_unless($request->input($field) === $value, 409);
                $authorization[$field] = $value;
            } else {
                abort_if($request->has($field), 409);
            }
        }

        $version = $this->parseVersion($request->input('node_backend_version'));
        abort_if($version === null, 409);
        if ($protocol === NodeProtocol::Tuic) {
            abort_if(version_compare(implode('.', $version), self::MINIMUM_TUIC_VERSION, '<'), 409);
        }

        $unlockProtocol = null;
        if ($request->has('unlock_protocol')) {
            abort_unless($request->input('unlock_protocol') === VpsUnlock::PROTOCOL, 409);
            $unlockProtocol = VpsUnlock::PROTOCOL;
        }
        if ($node->unlock_protocol !== $unlockProtocol) {
            Node::query()->whereKey($node->id)->toBase()->update(['unlock_protocol' => $unlockProtocol]);
            $node->unlock_protocol = $unlockProtocol;
        }

        return response()->json([
            'websocket' => ['enabled' => false],
            'settings' => ['pull_interval' => 60, 'push_interval' => 60],
            'reporting' => ['protocol' => 'nanmonee-traffic-v1', 'max_entries' => 1000],
            'authorization' => $authorization,
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * @return array<string, array{NodeProtocol, string}>
     */
    private function capabilities(): array
    {
        return [
            'hysteria2_identity_protocol' => [NodeProtocol::Hysteria2, 'nanmonee-hysteria2-identity-v1'],
            'anytls_auth_protocol' => [NodeProtocol::AnyTls, 'nanmonee-anytls-auth-v1'],
            'tuic_identity_protocol' => [NodeProtocol::Tuic, 'nanmonee-tuic-identity-v1'],
        ];
    }

    /**
     * Accepts the agent's dotted version with an optional build suffix and
     * returns its three numeric parts, or null when the agent did not send a
     * version this panel can reason about.
     *
     * @return array{int, int, int}|null
     */
    private function parseVersion(mixed $value): ?array
    {
        if (! is_string($value) || ! preg_match('/^\s*(\d+)\.(\d+)\.(\d+)(?:[-+][0-9A-Za-z.+-]+)?\s*$/', $value, $matches)) {
            return null;
        }

        return [(int) $matches[1], (int) $matches[2], (int) $matches[3]];
    }
}
