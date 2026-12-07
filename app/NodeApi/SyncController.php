<?php

namespace App\NodeApi;

use App\Enums\NodeProtocol;
use App\Models\MemberCredential;
use App\Models\SiteOutboundSetting;
use App\Services\NodeAccess;
use App\Services\OutboundRuleSets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SyncController
{
    public function config(Request $request, OutboundRuleSets $sets): JsonResponse
    {
        $node = $request->attributes->get('authenticated_node');
        $protocol = $node->protocol;
        $rules = [...SiteOutboundSetting::findOrFail(1)->outbound_rules, ...($node->outbound_rules ?? [])];
        abort_if($rules !== [] && $request->header('X-Nanmonee-Egress-Protocol') !== OutboundRules::PROTOCOL, 409);
        abort_if(OutboundRules::requiresExtendedAgent($rules)
            && $request->header('X-Nanmonee-Extended-Egress-Protocol') !== OutboundRules::EXTENDED_PROTOCOL, 409);
        abort_if(($node->warp_config !== null || OutboundRules::requiresWarpAgent($rules))
            && $request->header('X-Nanmonee-Warp-Protocol') !== OutboundRules::WARP_PROTOCOL, 409);
        abort_if(OutboundRules::requiresProtocolAgent($rules)
            && $request->header('X-Nanmonee-Protocol-Egress') !== OutboundRules::PROTOCOL_EGRESS, 409);
        $egress = $rules === [] ? [] : ['outbound_rules' => $rules];
        $tags = OutboundRules::ruleSetTags($rules);
        if ($tags !== []) {
            abort_unless($request->header('X-Nanmonee-Rule-Set-Protocol') === OutboundRules::RULE_SET_PROTOCOL, 409);
            $egress['rule_set'] = $sets->enabled($tags);
            abort_unless(count($egress['rule_set']) === count($tags), 503);
        }
        if ($node->warp_config !== null) {
            $egress['warp'] = WarpConfig::toAgentPayload($node->warp_config);
        }

        if ($protocol->usesCertificateFiles()) {
            $obfsPassword = $protocol === NodeProtocol::Hysteria2 ? $node->hysteria2_obfs_password : null;
            abort_if($obfsPassword !== null && $request->header('X-Nanmonee-Hysteria2-Obfs') !== 'salamander', 409);

            $certConfig = [
                'cert_mode' => 'file',
                'domain' => $node->server_name,
                'cert_file' => $node->tls_certificate_path,
                'key_file' => $node->tls_private_key_path,
            ];
            if ($node->certificate_id !== null) {
                abort_unless($request->header('X-Nanmonee-Managed-Cert') === 'nanmonee-managed-cert-v1', 409);
                $certificate = $node->certificate;
                abort_unless($certificate?->usable(), 409);
                $certConfig = [
                    'cert_mode' => 'managed',
                    'domain' => $node->server_name,
                    'certificate_id' => $certificate->id,
                    'revision' => $certificate->revision,
                    'certificate_pem' => $certificate->certificate_pem,
                    'private_key_pem' => $certificate->private_key_pem,
                ];
            }

            return $this->snapshot($request, [
                'protocol' => $protocol->value,
                'version' => 2,
                'listen_ip' => '::',
                'server_port' => $node->port,
                'kernel_type' => 'singbox',
                'server_name' => $node->server_name,
                'tls_settings' => ['server_name' => $node->server_name],
                'cert_config' => $certConfig,
                'base_config' => ['pull_interval' => 60, 'push_interval' => 60],
                ...($obfsPassword === null ? [] : ['obfs_password' => $obfsPassword]),
                ...$egress,
            ]);
        }

        return $this->snapshot($request, [
            'protocol' => 'vless',
            'listen_ip' => '::',
            'server_port' => $node->port,
            'network' => 'tcp',
            'tls' => 2,
            'flow' => 'xtls-rprx-vision',
            'decryption' => 'none',
            'kernel_type' => 'singbox',
            'tls_settings' => [
                'server_name' => $node->server_name,
                'dest' => $node->handshake_address . ':' . $node->handshake_port,
                'private_key' => $node->reality_private_key,
                'short_id' => [$node->reality_short_id],
            ],
            'base_config' => ['pull_interval' => 60, 'push_interval' => 60],
            ...$egress,
        ]);
    }

    public function users(Request $request, NodeAccess $access): JsonResponse
    {
        $node = $request->attributes->get('authenticated_node');
        $members = $access->members($node);

        $response = $this->snapshot($request, [
            'users' => $members->map(fn (MemberCredential $credential) => [
                'id' => $credential->user_id,
                'uuid' => $credential->connection_uuid,
                'speed_limit' => 0,
                'device_limit' => 0,
            ])->all()
        ]);
        // Keep ID provenance so delayed traffic survives later access-group changes.
        $grants = $members->map(
            fn (MemberCredential $credential) => [
                'node_id' => $node->id,
                'user_id' => $credential->user_id,
                'first_issued_at' => now(),
            ]
        )
            ->all();
        DB::transaction(
            static function () use ($grants): void {
                foreach (array_chunk($grants, 250) as $chunk) {
                    DB::table('node_traffic_grants')->insertOrIgnore($chunk);
                }
            },
            5
        );

        return $response;
    }

    private function snapshot(Request $request, array $data): JsonResponse
    {
        $response = response()->json($data)
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
        $response->setEtag(hash('sha256', $response->getContent()));
        $response->isNotModified($request);

        return $response;
    }
}
