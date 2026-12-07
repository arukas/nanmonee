<?php

namespace App\NodeApi;

use App\Models\Node;
use App\Models\Vps;
use App\Services\VpsNetworkLookup;
use App\Services\VpsUnlock;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Coordinates direct-egress service unlock detection per VPS.
 *
 * Only one active, recently seen representative node per VPS runs a check at a
 * time, avoiding redundant outbound probes from sibling instances on the same
 * host. Results are stored on the VPS record with a monotonic sampled_at guard.
 */
class UnlockController
{
    private const int MAX_REPORT_BYTES = 32768;

    public function task(Request $request): JsonResponse
    {
        /** @var Node $node */
        $node = $request->attributes->get('authenticated_node');

        $updates = ['last_seen_at' => now()];
        if ($request->header('X-Nanmonee-Unlock-Protocol') === VpsUnlock::PROTOCOL && $node->unlock_protocol !== VpsUnlock::PROTOCOL) {
            $updates['unlock_protocol'] = VpsUnlock::PROTOCOL;
            $node->unlock_protocol = VpsUnlock::PROTOCOL;
        }
        Node::query()->whereKey($node->id)->toBase()->update($updates);
        $node->last_seen_at = $updates['last_seen_at'];

        return response()->json(VpsUnlock::taskFor($node))
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function report(Request $request): JsonResponse
    {
        /** @var Node $node */
        $node = $request->attributes->get('authenticated_node');

        abort_unless($request->isJson() && strlen($request->getContent()) <= self::MAX_REPORT_BYTES, 422);

        $allowedServices = array_keys(VpsUnlock::services());
        $allowedStatuses = VpsUnlock::statuses();

        $publicIp = static function (string $attribute, mixed $value, Closure $fail): void {
            if ($value !== null && ! VpsNetworkLookup::publicIp($value)) {
                $fail('A public IP address is required.');
            }
        };

        $payload = $request->validate([
            'protocol' => ['required', 'string', Rule::in([VpsUnlock::PROTOCOL])],
            'agent_version' => ['required', 'string', 'max:32', 'regex:/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?$/'],
            'sampled_at' => [
                'required',
                'integer:strict',
                'min:'.now()->subMinutes(15)->timestamp,
                'max:'.now()->addMinute()->timestamp,
            ],
            'egress_ipv4' => ['present', 'nullable', 'ipv4', $publicIp],
            'egress_ipv6' => ['present', 'nullable', 'ipv6', $publicIp],
            'services' => ['required', 'array', 'min:1', 'max:'.count($allowedServices)],
            'services.*' => ['required', 'array:ipv4,ipv6'],
            'services.*.ipv4' => ['present', 'nullable', 'array:status,region,detail'],
            'services.*.ipv4.status' => ['required_with:services.*.ipv4', 'string', Rule::in($allowedStatuses)],
            'services.*.ipv4.region' => ['nullable', 'string', 'regex:/^[A-Z]{2}$/'],
            'services.*.ipv4.detail' => ['nullable', 'string', 'max:120'],
            'services.*.ipv6' => ['present', 'nullable', 'array:status,region,detail'],
            'services.*.ipv6.status' => ['required_with:services.*.ipv6', 'string', Rule::in($allowedStatuses)],
            'services.*.ipv6.region' => ['nullable', 'string', 'regex:/^[A-Z]{2}$/'],
            'services.*.ipv6.detail' => ['nullable', 'string', 'max:120'],
        ]);

        // Reject unknown service keys explicitly so snapshots stay bounded to the declared whitelist.
        foreach (array_keys($payload['services']) as $serviceKey) {
            if (! in_array($serviceKey, $allowedServices, true)) {
                abort(422, 'Unknown service key.');
            }
        }

        $normalizedServices = [];
        foreach ($allowedServices as $serviceKey) {
            if (! array_key_exists($serviceKey, $payload['services'])) {
                continue;
            }
            $pair = $payload['services'][$serviceKey];
            $normalizedServices[$serviceKey] = [
                'ipv4' => $this->normalizeEntry($pair['ipv4'] ?? null),
                'ipv6' => $this->normalizeEntry($pair['ipv6'] ?? null),
            ];
        }

        $snapshot = [
            'schema_version' => 1,
            'reported_by_node_id' => $node->id,
            'agent_version' => $payload['agent_version'],
            'egress_ipv4' => $payload['egress_ipv4'],
            'egress_ipv6' => $payload['egress_ipv6'],
            'services' => $normalizedServices,
        ];

        $sampledAt = gmdate('Y-m-d H:i:s', $payload['sampled_at']);

        $updated = Vps::query()
            ->whereKey($node->vps_id)
            ->where(fn ($query) => $query->whereNull('unlock_checked_at')->orWhere('unlock_checked_at', '<', $sampledAt))
            ->toBase()
            ->update([
                'unlock_checked_at' => $sampledAt,
                'unlock_snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
            ]);

        Node::query()->whereKey($node->id)->toBase()->update([
            'last_seen_at' => now(),
            'unlock_protocol' => VpsUnlock::PROTOCOL,
        ]);

        return response()->json([
            'accepted' => $updated === 1,
            'reason' => $updated === 1 ? null : 'stale_sample',
        ])->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    /**
     * @param  array<string, mixed>|null  $entry
     * @return array{status: string, region: string|null, detail: string|null}|null
     */
    private function normalizeEntry(?array $entry): ?array
    {
        if ($entry === null) {
            return null;
        }

        return [
            'status' => (string) $entry['status'],
            'region' => $entry['region'] ?? null,
            'detail' => isset($entry['detail']) && trim((string) $entry['detail']) !== ''
                ? trim((string) $entry['detail'])
                : null,
        ];
    }
}
