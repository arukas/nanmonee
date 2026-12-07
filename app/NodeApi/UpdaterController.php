<?php

namespace App\NodeApi;

use App\Models\NodeRelease;
use App\Models\Vps;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The root-side updater's single endpoint: "what am I, and what should I run".
 *
 * The request carries the updater's own version and what is currently active on
 * the host; the response is either `noop` or the exact release to install,
 * including every digest the updater must verify before touching a file. The
 * panel never trusts the host's claim, it only records it.
 */
class UpdaterController
{
    /** How long a dispatched request stays actionable before it is stale. */
    public const int REQUEST_TTL_MINUTES = 60;

    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'updater_version' => ['required', 'string', 'max:32', 'regex:/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?$/'],
            'current_version' => ['present', 'nullable', 'string', 'max:32'],
            'current_release' => ['present', 'nullable', 'string', 'max:200'],
            'result' => ['present', 'nullable', 'array:request_id,outcome,installed_version,error'],
            // `result` is present-but-null on a plain poll, so the required rules
            // hang off the request id: only a real result has to carry an outcome,
            // and a success may omit both optional fields.
            'result.request_id' => ['required_with:result', 'uuid'],
            'result.outcome' => ['required_with:result', 'string', 'in:succeeded,failed'],
            'result.installed_version' => ['nullable', 'string', 'max:32'],
            'result.error' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var int $vpsId */
        $vpsId = $request->attributes->get('authenticated_vps_id');

        return DB::transaction(function () use ($data, $vpsId): JsonResponse {
            /** @var Vps $vps */
            $vps = Vps::query()->lockForUpdate()->findOrFail($vpsId);
            $now = now();

            $vps->forceFill([
                'updater_last_seen_at' => $now,
                'updater_version' => $data['updater_version'],
            ]);

            if (isset($data['result'])) {
                $this->applyResult($vps, $data['result'], $now);
            }

            $release = $vps->nodeRelease;
            $instruction = $this->instruction($vps, $release, $data['current_version'], $now);

            $vps->save();

            return response()
                ->json($instruction)
                ->header('Cache-Control', 'no-store, private');
        }, 5);
    }

    /**
     * Record the outcome of the request the updater just executed. A result for
     * any other request id is ignored rather than written: an old timer run must
     * never clear a newer request.
     *
     * @param  array<string, mixed>  $result
     */
    private function applyResult(Vps $vps, array $result, CarbonInterface $now): void
    {
        if ($vps->upgrade_request_id !== $result['request_id']) {
            return;
        }

        $vps->forceFill([
            'upgrade_completed_at' => $now,
            'upgrade_outcome' => $result['outcome'],
            'upgrade_error' => $result['outcome'] === 'failed' ? ($result['error'] ?? '未提供原因') : null,
        ]);
    }

    /**
     * Decide what the host should do next.
     *
     * A missing or inactive target, a version the host already runs, or an
     * expired request all resolve to `noop`, because the updater must never
     * guess: no instruction means no change.
     *
     * @return array<string, mixed>
     */
    private function instruction(Vps $vps, ?NodeRelease $release, ?string $currentVersion, CarbonInterface $now): array
    {
        $base = ['request_id' => null, 'action' => 'noop'];

        if (! $vps->is_active) {
            return $base + ['reason' => 'vps_inactive'];
        }
        if ($release === null || ! $release->is_active) {
            return $base + ['reason' => 'no_release'];
        }
        if ($vps->upgrade_request_id === null) {
            return $base + ['reason' => 'no_request'];
        }
        if ($vps->upgrade_outcome === 'succeeded') {
            return $base + ['reason' => 'completed'];
        }
        if ($vps->upgrade_requested_at === null || $vps->upgrade_requested_at->lessThan($now->subMinutes(self::REQUEST_TTL_MINUTES))) {
            return $base + ['reason' => 'expired'];
        }
        // The host already runs the target: the request is satisfied even if the
        // success report never arrived, so a reinstall is not forced.
        if ($currentVersion === $release->version) {
            $vps->forceFill([
                'upgrade_outcome' => 'succeeded',
                'upgrade_completed_at' => $now,
                'upgrade_error' => null,
            ]);

            return $base + ['reason' => 'already_running'];
        }

        return [
            'request_id' => $vps->upgrade_request_id,
            'action' => 'install',
            'reason' => $vps->upgrade_outcome === 'failed' ? 'retry' : 'requested',
            'version' => $release->version,
            'artifacts' => array_map(fn (string $field): array => [
                'url' => $release->download_base.'/'.array_search($field, NodeRelease::ARTIFACTS, true),
                'sha256' => $release->{$field},
            ], NodeRelease::ARTIFACTS),
            'restart_units' => $vps->nodes()->where('is_active', true)->orderBy('id')->pluck('id')
                ->map(fn (int $id): string => 'nanmonee-node@'.$id.'.service')->all(),
        ];
    }
}
