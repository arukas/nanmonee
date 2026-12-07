<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use App\Models\VpsOperation;
use App\Models\User;
use App\Models\Node;
use App\Models\Vps;
use Carbon\CarbonInterface;

class VpsUnlock
{
    public const string PROTOCOL = 'nanmonee-unlock-v1';

    /** @return array<string, array{label: string, short_label: string, group: string}> */
    public static function services(): array
    {
        /** @var array<string, array{label: string, short_label: string, group: string}> $services */
        $services = config('vps-unlock.services', []);

        return $services;
    }

    /** @return array<string, string> */
    public static function groups(): array
    {
        /** @var array<string, string> $groups */
        $groups = config('vps-unlock.groups', []);

        return $groups;
    }

    /** @return list<string> */
    public static function memberServiceKeys(): array
    {
        /** @var list<string> $keys */
        $keys = config('vps-unlock.member_services', []);

        return $keys;
    }

    /** @return list<string> */
    public static function statuses(): array
    {
        /** @var list<string> $statuses */
        $statuses = config('vps-unlock.statuses', []);

        return $statuses;
    }

    /**
     * Picks a single active, recently communicating node on this VPS that
     * advertised the unlock protocol, so multi-node hosts probe only once.
     */
    public static function representativeNodeId(int $vpsId): ?int
    {
        $id = Node::query()
            ->where('vps_id', $vpsId)
            ->where('is_active', true)
            ->where('unlock_protocol', self::PROTOCOL)
            ->where('last_seen_at', '>=', now()->subSeconds(Node::COMMUNICATION_TIMEOUT_SECONDS))
            ->orderBy('id')
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    public static function hasCapableOnlineNode(Vps $vps): bool
    {
        return self::representativeNodeId($vps->id) !== null;
    }

    public static function requestRefresh(User $actor, Vps $vps): array
    {
        if (! self::hasCapableOnlineNode($vps)) {
            return ['status' => 'not_ready'];
        }

        $key = 'vps-unlock:'.$vps->id.':'.$vps->public_address;
        $cooldown = (int) config('vps-unlock.manual_cooldown_seconds', 300);
        $accepted = RateLimiter::attempt($key, 1, function () use ($actor, $vps): void {
            DB::transaction(function () use ($actor, $vps): void {
                $requestedAt = now();
                Vps::query()->whereKey($vps->id)->toBase()->update([
                    'unlock_check_requested_at' => $requestedAt,
                ]);
                VpsOperation::create([
                    'vps_id' => $vps->id,
                    'actor_id' => $actor->id,
                    'action' => 'unlock_check_requested',
                    'values_after' => [
                        'public_address' => $vps->public_address,
                        'unlock_check_requested_at' => $requestedAt->toIso8601String(),
                    ],
                ]);
            }, 5);
        }, $cooldown);

        return $accepted
            ? ['status' => 'queued', 'requested_at' => $vps->refresh()->unlock_check_requested_at?->toIso8601String()]
            : ['status' => 'rate_limited', 'retry_after_seconds' => RateLimiter::availableIn($key)];
    }

    /**
     * Builds the polling response for GET /api/node/v1/unlock.
     *
     * @return array<string, mixed>
     */
    public static function taskFor(Node $node): array
    {
        if (! $node->is_active || $node->unlock_protocol !== self::PROTOCOL) {
            return ['should_run' => false];
        }

        if (self::representativeNodeId($node->vps_id) !== $node->id) {
            return ['should_run' => false];
        }

        $vps = $node->relationLoaded('vps') ? $node->vps : $node->vps()->first();
        if (! $vps instanceof Vps || ! $vps->is_active) {
            return ['should_run' => false];
        }

        $checkedAt = $vps->unlock_checked_at;
        $requestedAt = $vps->unlock_check_requested_at;
        $interval = (int) config('vps-unlock.auto_interval_seconds', 21600);

        $manualDue = $requestedAt !== null && ($checkedAt === null || $requestedAt->greaterThan($checkedAt));
        $autoDue = $checkedAt === null || $checkedAt->lessThanOrEqualTo(now()->subSeconds($interval));

        if (! $manualDue && ! $autoDue) {
            return ['should_run' => false];
        }

        $taskId = $manualDue
            ? 'req:'.$requestedAt->timestamp
            : 'due:'.($checkedAt?->timestamp ?? 0);

        return [
            'should_run' => true,
            'protocol' => self::PROTOCOL,
            'task_id' => $taskId,
            'services' => array_keys(self::services()),
            'families' => ['ipv4', 'ipv6'],
            'timeout_ms' => (int) config('vps-unlock.timeout_ms', 8000),
        ];
    }

    /**
     * Formats one per-family service verdict for Blade views.
     *
     * @param  array<string, mixed>|null  $entry
     * @return array{tone: string, text: string, region: string|null, detail: string|null, status: string|null}
     */
    public static function presentEntry(?array $entry, string $serviceKey): array
    {
        if ($entry === null || ! isset($entry['status']) || ! is_string($entry['status'])) {
            return [
                'tone' => 'neutral',
                'text' => '未检测',
                'region' => null,
                'detail' => null,
                'status' => null,
            ];
        }

        $status = $entry['status'];
        $region = isset($entry['region']) && is_string($entry['region']) && $entry['region'] !== ''
            ? $entry['region']
            : null;
        $detail = isset($entry['detail']) && is_string($entry['detail']) && $entry['detail'] !== ''
            ? $entry['detail']
            : null;

        if ($serviceKey === 'claude' && $detail === '地区支持（网页需浏览器验证）') {
            $detail = null;
        }

        $isGoogleFamilyCn = in_array($serviceKey, ['google', 'youtube'], true) && $region === 'CN';

        if ($isGoogleFamilyCn && $status !== 'blocked' && $status !== 'error') {
            return [
                'tone' => 'warning',
                'text' => 'CN · 送中',
                'region' => 'CN',
                'detail' => $detail,
                'status' => $status,
            ];
        }

        return match ($status) {
            'unlocked' => [
                'tone' => 'active',
                'text' => $region !== null ? '可用 · '.$region : '可用',
                'region' => $region,
                'detail' => $detail,
                'status' => $status,
            ],
            'restricted' => [
                'tone' => 'warning',
                'text' => $region !== null ? '受限 · '.$region : '受限',
                'region' => $region,
                'detail' => $detail,
                'status' => $status,
            ],
            'blocked' => [
                'tone' => 'inactive',
                'text' => $region !== null ? '不可用 · '.$region : '不可用',
                'region' => $region,
                'detail' => $detail,
                'status' => $status,
            ],
            default => [
                'tone' => 'neutral',
                'text' => '检测失败',
                'region' => $region,
                'detail' => $detail,
                'status' => $status,
            ],
        };
    }

    /**
     * Projects ONLY the five member-visible services and timestamp. Never
     * exposes VPS name, public address, egress IPs, reporter node, or other
     * services.
     *
     * @return array{
     *     checked_at: CarbonInterface|null,
     *     items: list<array{key: string, label: string, tone: string, text: string, short_text: string}>
     * }
     */
    public static function memberSummary(?Vps $vps): array
    {
        if (! $vps instanceof Vps || ! is_array($vps->unlock_snapshot) || $vps->unlock_checked_at === null) {
            return ['checked_at' => null, 'items' => []];
        }

        $allServices = self::services();
        $reported = is_array($vps->unlock_snapshot['services'] ?? null) ? $vps->unlock_snapshot['services'] : [];
        $items = [];

        foreach (self::memberServiceKeys() as $key) {
            if (! isset($allServices[$key])) {
                continue;
            }
            $pair = is_array($reported[$key] ?? null) ? $reported[$key] : [];
            $entry = is_array($pair['ipv4'] ?? null)
                ? $pair['ipv4']
                : (is_array($pair['ipv6'] ?? null) ? $pair['ipv6'] : null);

            $presented = self::presentEntry($entry, $key);
            $shortText = match (true) {
                in_array($key, ['google', 'youtube'], true) && $presented['region'] === 'CN' && $presented['status'] !== 'blocked' && $presented['status'] !== 'error' => 'CN 送中',
                $presented['status'] === 'unlocked' => $presented['region'] ?? '可用',
                $presented['status'] === 'restricted' => $presented['region'] !== null ? $presented['region'].' 受限' : '受限',
                $presented['status'] === 'blocked' => '不可用',
                $presented['status'] === 'error' => '失败',
                default => '未测',
            };

            $items[] = [
                'key' => $key,
                'label' => $allServices[$key]['short_label'],
                'tone' => $presented['tone'],
                'text' => $presented['text'],
                'short_text' => $shortText,
            ];
        }

        return [
            'checked_at' => $vps->unlock_checked_at,
            'items' => $items,
        ];
    }

    public static function formatTime(?CarbonInterface $at, string $timezone): ?string
    {
        return $at?->setTimezone($timezone)->format('Y-m-d H:i');
    }

    public static function isStale(?CarbonInterface $checkedAt): bool
    {
        if ($checkedAt === null) {
            return false;
        }

        return $checkedAt->lessThan(now()->subSeconds((int) config('vps-unlock.stale_after_seconds', 43200)));
    }
}
