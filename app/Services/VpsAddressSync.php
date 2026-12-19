<?php

namespace App\Services;

use App\Jobs\RefreshVpsNetwork;
use App\Models\Node;
use App\Models\Vps;
use App\Models\VpsOperation;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Tracks the public IP each VPS's agents actually communicate from and, when
 * enabled for literal-IP VPS records, safely converges `public_address` after
 * the new IP stays consistent across polling cycles.
 */
class VpsAddressSync
{
    /** Require two independent polling cycles before updating `public_address`. */
    public const int CONFIRMATION_SECONDS = 60;

    private const int STEADY_REFRESH_SECONDS = 60;

    private const int DRIFT_REFRESH_SECONDS = 15;

    public static function normalizePublicIp(?string $ip): ?string
    {
        if (! VpsNetworkLookup::publicIp($ip)) {
            return null;
        }

        $packed = @inet_pton($ip);
        if ($packed === false) {
            return null;
        }

        $normalized = @inet_ntop($packed);

        return is_string($normalized) ? $normalized : null;
    }

    public function observe(Node $node, ?string $rawIp, CarbonInterface $seenAt): void
    {
        $seenAt = $seenAt->toImmutable();
        $ip = self::normalizePublicIp($rawIp);
        if ($ip === null) {
            return;
        }

        $loadedVps = $node->relationLoaded('vps') ? $node->vps : null;
        if ($loadedVps instanceof Vps && $this->shouldSkipWrite($loadedVps, $ip, $seenAt)) {
            return;
        }

        try {
            DB::transaction(function () use ($node, $ip, $seenAt): void {
                // Acquire writer lock before inspecting or mutating the VPS row.
                DB::table('vps')->where('id', $node->vps_id)->update(['id' => DB::raw('id')]);
                $vps = Vps::query()->find($node->vps_id);
                if (! $vps instanceof Vps || ! $vps->is_active) {
                    return;
                }

                $publicFamily = $vps->publicAddressFamily();
                $ipFamily = Vps::ipFamily($ip);
                if ($publicFamily !== null && $ipFamily !== $publicFamily && $vps->observed_ip !== null && Vps::ipFamily($vps->observed_ip) === $publicFamily) {
                    return;
                }

                if ($vps->observed_ip_at !== null && $vps->observed_ip_at->greaterThan($seenAt)) {
                    return;
                }

                if ($vps->observed_ip !== $ip) {
                    $vps->forceFill([
                        'observed_ip' => $ip,
                        'observed_ip_since' => $seenAt,
                        'observed_ip_at' => $seenAt,
                    ])->save();

                    return;
                }

                $eligible = $vps->auto_sync_public_address
                    && $publicFamily !== null
                    && $ipFamily === $publicFamily
                    && $vps->public_address !== $ip
                    && $vps->observed_ip_since !== null
                    && $vps->observed_ip_since->lessThanOrEqualTo($seenAt->subSeconds(self::CONFIRMATION_SECONDS));

                if (! $eligible) {
                    $refreshInterval = $vps->public_address === $ip ? self::STEADY_REFRESH_SECONDS : self::DRIFT_REFRESH_SECONDS;
                    if ($vps->observed_ip_at === null || $vps->observed_ip_at->lessThanOrEqualTo($seenAt->subSeconds($refreshInterval))) {
                        $vps->forceFill(['observed_ip_at' => $seenAt])->save();
                    }

                    return;
                }

                if ($this->hasConflictingActiveSibling($vps, $node, $ip, $publicFamily, $seenAt)) {
                    $vps->forceFill(['observed_ip_at' => $seenAt])->save();

                    return;
                }

                if (Vps::query()->where('public_address', $ip)->whereKeyNot($vps->id)->exists()) {
                    $vps->forceFill(['observed_ip_at' => $seenAt])->save();

                    return;
                }

                $before = VpsManagement::snapshot($vps);
                $hadNetworkSnapshot = $vps->network_snapshot !== null;
                $unlockMatchesNewIp = ($vps->unlock_snapshot['egress_ipv4'] ?? null) === $ip
                    || ($vps->unlock_snapshot['egress_ipv6'] ?? null) === $ip;

                $updates = [
                    'public_address' => $ip,
                    'observed_ip' => $ip,
                    'observed_ip_at' => $seenAt,
                    'network_snapshot' => null,
                    'network_measurement' => null,
                    'network_measured_at' => null,
                ];
                if (! $unlockMatchesNewIp) {
                    $updates['unlock_snapshot'] = null;
                    $updates['unlock_checked_at'] = null;
                    $updates['unlock_check_requested_at'] = null;
                }

                $vps->forceFill($updates)->save();

                VpsOperation::create([
                    'vps_id' => $vps->id,
                    'actor_id' => null,
                    'action' => 'address_synced',
                    'values_before' => $before,
                    'values_after' => VpsManagement::snapshot($vps),
                ]);

                if ($hadNetworkSnapshot) {
                    RefreshVpsNetwork::dispatch($vps->id, $ip)->afterCommit();
                }
            }, 5);
        } catch (QueryException $exception) {
            // Never let a transient sync/uniqueness race fail an authenticated node API call.
            Log::warning('VPS observed IP sync skipped due to database error', [
                'vps_id' => $node->vps_id,
                'exception_type' => $exception::class,
            ]);
        }
    }

    private function shouldSkipWrite(Vps $vps, string $ip, CarbonImmutable $seenAt): bool
    {
        $publicFamily = $vps->publicAddressFamily();
        $ipFamily = Vps::ipFamily($ip);
        if ($publicFamily !== null && $ipFamily !== $publicFamily && $vps->observed_ip !== null && Vps::ipFamily($vps->observed_ip) === $publicFamily) {
            return true;
        }

        if ($vps->observed_ip !== $ip || $vps->observed_ip_at === null) {
            return false;
        }

        if ($vps->public_address === $ip) {
            return $vps->observed_ip_at->greaterThan($seenAt->subSeconds(self::STEADY_REFRESH_SECONDS));
        }

        $waitingForConfirmation = $vps->auto_sync_public_address
            && $publicFamily !== null
            && $ipFamily === $publicFamily
            && $vps->observed_ip_since !== null
            && $vps->observed_ip_since->lessThanOrEqualTo($seenAt->subSeconds(self::CONFIRMATION_SECONDS));

        if ($waitingForConfirmation) {
            return false;
        }

        return $vps->observed_ip_at->greaterThan($seenAt->subSeconds(self::DRIFT_REFRESH_SECONDS));
    }

    private function hasConflictingActiveSibling(Vps $vps, Node $node, string $ip, string $family, CarbonImmutable $seenAt): bool
    {
        return Node::query()
            ->where('vps_id', $vps->id)
            ->where('id', '!=', $node->id)
            ->where('is_active', true)
            ->whereNotNull('last_seen_ip')
            ->where('last_seen_ip', '!=', $ip)
            ->where('last_seen_at', '>=', $seenAt->subSeconds(self::CONFIRMATION_SECONDS))
            ->get(['last_seen_ip'])
            ->contains(fn (Node $sibling): bool => Vps::ipFamily($sibling->last_seen_ip) === $family);
    }
}
