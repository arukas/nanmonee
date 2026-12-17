<?php

namespace App\Http\Controllers;

use App\Enums\CertificateSource;
use App\Enums\NodeProtocol;
use App\Models\MemberCredential;
use App\Services\NodeAccess;
use App\Subscriptions\AgeEncryption;
use App\Subscriptions\AutoSubscription;
use App\Subscriptions\QuantumultX;
use App\Subscriptions\SubscriptionDomains;
use App\Subscriptions\SubscriptionFormat;
use App\Subscriptions\SubscriptionNodeName;
use App\Subscriptions\SubscriptionTemplates;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class SubscriptionController extends Controller
{
    public const TOKEN_PATTERN = '[0-9a-f]{32}(?:[0-9a-f]{32})?';

    public function __construct(private NodeAccess $access, private SubscriptionTemplates $templates)
    {
    }

    public function __invoke(Request $request, SubscriptionFormat $format): Response
    {
        return $this->export($request, $format);
    }

    public function auto(Request $request): Response
    {
        $token = $this->queryToken($request);

        return DB::transaction(function () use ($request, $token): Response {
            $credential = $this->credential($request, $token);
            $target = AutoSubscription::detect($request->userAgent());
            abort_if($target->channel === 'sub-store' && $credential->substore_encrypted, 403);
            $response = $this->memberConfig($credential, $target->format, $target->format === SubscriptionFormat::QuantumultX, $target->channel, SubscriptionDomains::originFor($request));

            return $this->profileHeaders($response, $credential)->header('Vary', 'User-Agent');
        });
    }

    public function download(Request $request, SubscriptionFormat $format): Response
    {
        abort_unless($request->isSecure(), 400);
        abort_unless($request->getContent() === '' && $request->server('QUERY_STRING', '') === '', 400);

        return DB::transaction(function () use ($request, $format): Response {
            $credential = $request->user()?->credential()->first();
            abort_unless($credential, 403);
            $request->attributes->set('subscription_user_id', $credential->user_id);

            return $this->memberConfig($credential, $format, origin: SubscriptionDomains::originFor($request));
        });
    }

    private function memberConfig(MemberCredential $credential, SubscriptionFormat $format, bool $nodeList = false, ?string $channel = null, ?string $origin = null): Response
    {
        abort_unless($credential->allowsFormat($channel ?? $format->value), 403);
        $nodes = $this->publicNodes($this->access->nodes($credential), $format);

        return $this->configResponse($credential, $format, $nodes, $nodeList, $channel, $origin);
    }

    public function scoped(Request $request, string $channel, int $credentialId): Response
    {
        return $this->export($request, SubscriptionFormat::Mihomo, channel: $channel, credentialId: $credentialId);
    }

    public function quantumultNodes(Request $request): Response
    {
        return $this->export($request, SubscriptionFormat::QuantumultX, nodeList: true);
    }

    public function legacy(Request $request, string $token): Response
    {
        abort_unless($request->isSecure(), 400);
        $query = $request->server('QUERY_STRING', '');
        abort_unless($request->getContent() === '' && strlen($query) <= 2048, 401);

        $flag = $request->query('flag');
        $types = $request->query('types');
        $filter = $request->query('filter');
        foreach ([$flag, $types, $filter] as $option) {
            abort_unless($option === null || is_string($option) && mb_check_encoding($option, 'UTF-8'), 400);
        }
        return DB::transaction(function () use ($request, $flag, $filter, $token, $types): Response {
            $credential = $this->credential($request, $token);
            $nodes = $this->access->nodes($credential);
            abort_if($nodes->isEmpty(), 403);
            $format = $this->legacyFormat($flag ?? $request->userAgent() ?? '');
            $nodeList = $format === SubscriptionFormat::QuantumultX;
            $request->attributes->set('subscription_format', $nodeList ? 'qx-nodes' : $format->value);
            $publicNodes = $this->publicNodes($this->filterLegacyNodes($nodes, $types, $filter), $format);

            return $this->profileHeaders($this->configResponse($credential, $format, $publicNodes, $nodeList, origin: SubscriptionDomains::originFor($request)), $credential);
        });
    }

    private function profileHeaders(Response $response, MemberCredential $credential): Response
    {
        $assignment = $credential->user?->assignment?->load('plan');
        abort_unless($assignment, 403);
        $rolledOver = $assignment->weeklyResetDue(\Carbon\CarbonImmutable::now());

        return $response->header('Subscription-Userinfo', sprintf(
            'upload=%d; download=%d; total=%d; expire=%d',
            $rolledOver ? 0 : $assignment->upload_bytes,
            $rolledOver ? 0 : $assignment->download_bytes,
            $assignment->quotaBytes() ?? 0,
            $assignment->expires_at?->getTimestamp() ?? 0
        ))->header('Profile-Update-Interval', '24');
    }

    private function queryToken(Request $request): string
    {
        abort_unless($request->isSecure(), 400);
        abort_unless($request->getContent() === ''
            && preg_match('/\Atoken=('.self::TOKEN_PATTERN.')\z/', $request->server('QUERY_STRING', ''), $matches), 401);

        return $matches[1];
    }

    private function export(Request $request, SubscriptionFormat $format, bool $nodeList = false, ?string $channel = null, ?int $credentialId = null): Response
    {
        $token = $this->queryToken($request);

        // Read the token, UUID and authorization from one snapshot during concurrent rotations.
        return DB::transaction(function () use ($request, $format, $token, $nodeList, $channel, $credentialId): Response {
            if ($channel === null) {
                $credential = $this->credential($request, $token);
            } else {
                $credential = MemberCredential::find($credentialId);
                abort_unless($credential && hash_equals($credential->channelToken($channel), $token), 401);
                $request->attributes->set('subscription_user_id', $credential->user_id);
            }
            $nodes = $this->access->nodes($credential);

            $response = $this->configResponse($credential, $format, $this->publicNodes($nodes, $format), $nodeList, $channel, SubscriptionDomains::originFor($request));

            return $format === SubscriptionFormat::Shadowrocket ? $this->profileHeaders($response, $credential) : $response;
        });
    }

    private function credential(Request $request, string $token): MemberCredential
    {
        $credential = MemberCredential::where('subscription_token_hash', hash('sha256', $token))->first();
        abort_unless($credential, 401);
        $request->attributes->set('subscription_user_id', $credential->user_id);

        return $credential;
    }

    private function legacyFormat(string $client): SubscriptionFormat
    {
        $client = strtolower(rawurldecode($client));
        abort_if(preg_match('/loon|surge|stash|surfboard|shadowsocks|passwall|ssrplus|sagernet/', $client), 406);

        return match (true) {
            preg_match('/(?:quantumult[ -]?x|quanx|\bqx\b)/', $client) === 1 => SubscriptionFormat::QuantumultX,
            preg_match('/sing-?box|hiddify|\bsfm\b/', $client) === 1 => SubscriptionFormat::SingBox,
            str_contains($client, 'shadowrocket') => SubscriptionFormat::Shadowrocket,
            str_contains($client, 'v2rayn') => SubscriptionFormat::V2rayN,
            default => SubscriptionFormat::Mihomo,
        };
    }

    private function filterLegacyNodes(Collection $nodes, ?string $types, ?string $filter): Collection
    {
        $allowed = $types === 'all' ? [] : array_filter(array_map(
            fn (string $type) => match ($type) {
                'hysteria', 'hy2' => 'hysteria2',
                default => $type,
            },
            array_map('trim', preg_split('/[|,｜]+/u', $types ?? ''))
        ));
        $keywords = $filter !== null && mb_strlen($filter) <= 20
            ? array_filter(array_map('trim', preg_split('/[|,｜]+/u', $filter))) : [];

        return $nodes->filter(fn ($node) => ($allowed === [] || in_array($node->getRawOriginal('protocol'), $allowed, true))
            && ($keywords === [] || array_any($keywords, fn (string $keyword) => mb_stripos($node->name, $keyword) !== false)));
    }

    private function publicNodes(Collection $nodes, SubscriptionFormat $format): array
    {
        $nodes->load('certificate');
        abort_if($nodes->isEmpty(), 403);
        $publicNodes = [];
        foreach ($nodes as $node) {
            $protocol = NodeProtocol::tryFrom((string) $node->getRawOriginal('protocol'));
            abort_unless($protocol, 409);
            if (! $format->supports($protocol)) {
                continue;
            }
            $publicNodes[] = [
                'name' => SubscriptionNodeName::format($node, $format === SubscriptionFormat::QuantumultX ? QuantumultX::sanitizeName($node->name) : null),
                'original_name' => $node->name,
                'protocol' => $protocol->value,
                'server' => $node->connectionAddress(), 'port' => $node->connectionPort(), 'server_name' => $node->server_name,
                'public_key' => $node->reality_public_key, 'short_id' => $node->reality_short_id,
                'tls_insecure' => $node->certificate?->source === CertificateSource::SelfSigned,
                ...($protocol === NodeProtocol::Hysteria2 ? [
                    'hysteria2_ports' => $node->hysteria2_ports,
                    'hysteria2_obfs_password' => $node->hysteria2_obfs_password,
                    'hysteria2_up_mbps' => $node->hysteria2_up_mbps,
                    'hysteria2_down_mbps' => $node->hysteria2_down_mbps,
                ] : []),
            ];
        }
        abort_if($publicNodes === [], 409);

        return $publicNodes;
    }

    private function configResponse(MemberCredential $credential, SubscriptionFormat $format, array $publicNodes, bool $nodeList, ?string $channel = null, ?string $origin = null): Response
    {
        abort_unless($credential->allowsFormat($channel ?? $format->value), 403);
        $uuid = $credential->connection_uuid;
        if ($nodeList) {
            $body = (new QuantumultX())->nodeList($publicNodes, $uuid);
        } elseif (! $format->supportsTemplate()) {
            $body = $format->render($publicNodes, $uuid);
        } else {
            $template = $channel === 'sub-store' ? "proxies: {{nodes}}\n" : $this->templates->effective($format, $credential->user_id);
            $body = $format->render($publicNodes, $uuid, $template, $origin);
        }
        $filename = $nodeList ? 'qx-nodes.txt' : ($channel ?? $format->value).'.'.$format->extension();
        $type = $format->contentType();
        if ($channel === 'mihomo-age' || ($channel === 'sub-store' && $credential->substore_encrypted)) {
            abort_unless($credential->age_public_key, 409);
            $body = AgeEncryption::encrypt($credential->age_public_key, $body);
            $filename .= '.age';
            $type = 'text/plain';
        }

        return response($body, 200, [
            'Content-Type' => $type.'; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="nanmonee-'.$filename.'"',
            'Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer', 'X-Content-Type-Options' => 'nosniff',
            'X-Subscription-Version' => $format->value.'/'.$format->minimumVersion(),
        ]);
    }
}
