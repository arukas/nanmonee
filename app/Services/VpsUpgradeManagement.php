<?php

namespace App\Services;

use App\Models\NodeRelease;
use App\Models\User;
use App\Models\Vps;
use App\NodeApi\UpdaterController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class VpsUpgradeManagement
{
    public function __construct(private VpsUpdaterInstallScript $scripts)
    {
    }

    public function request(User $actor, Vps $vps, mixed $releaseId): string|false
    {
        abort_unless($vps->is_active, 409, '该 VPS 已停用，请先启用后再提交升级。');
        $data = Validator::validate([
            'node_release_id' => filter_var($releaseId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]),
        ], [
            'node_release_id' => ['required', 'integer:strict', Rule::exists('node_releases', 'id')->where('is_active', true)],
        ]);

        return RateLimiter::attempt($this->rateKey($vps), 1, fn (): string => DB::transaction(function () use ($actor, $vps, $data): string {
            $this->lock($vps);
            abort_unless($vps->is_active, 409, '该 VPS 已停用，请先启用后再提交升级。');
            $releaseId = $data['node_release_id'];
            $available = NodeRelease::query()->whereKey($releaseId)->where('is_active', true)->toBase()->update(['id' => DB::raw('id')]);
            abort_unless($available === 1, 409, '该版本已停用，不能指定为升级目标。');
            $before = $this->snapshot($vps);

            $vps->forceFill([
                'node_release_id' => $releaseId,
                'upgrade_request_id' => (string) Str::uuid(),
                'upgrade_requested_at' => now(),
                'upgrade_requested_by' => $actor->id,
                'upgrade_completed_at' => null,
                'upgrade_outcome' => null,
                'upgrade_error' => null,
            ])->save();

            $this->record($actor, $vps, 'upgrade_requested', $before);

            return $vps->upgrade_request_id;
        }, 5), 60);
    }

    public function retryAfter(Vps $vps): int
    {
        return RateLimiter::availableIn($this->rateKey($vps));
    }

    public function cancel(User $actor, Vps $vps, ?string $requestId): void
    {
        DB::transaction(function () use ($actor, $vps, $requestId): void {
            $this->lock($vps);
            abort_if($requestId === null || $vps->upgrade_request_id !== $requestId || $vps->upgrade_outcome !== null, 409, '没有与请求号匹配的可撤销升级。');
            $before = $this->snapshot($vps);
            $vps->forceFill([
                'upgrade_request_id' => null,
                'upgrade_requested_at' => null,
                'upgrade_requested_by' => null,
            ])->save();
            $this->record($actor, $vps, 'upgrade_cancelled', $before);
        }, 5);
    }

    public function status(Vps $vps, ?string $requestId): array
    {
        $requestId ??= $vps->upgrade_request_id;
        $summary = [
            'vps_id' => $vps->id,
            'upgrade_request_id' => $requestId,
            'updater_version' => $vps->updater_version,
            'updater_last_seen_at' => $vps->updater_last_seen_at?->toIso8601String(),
        ];

        if ($vps->upgrade_request_id === $requestId) {
            $status = $vps->upgradeState();
            $expired = $status === 'pending' && ($vps->upgrade_requested_at === null
                || $vps->upgrade_requested_at->lt(now()->subMinutes(UpdaterController::REQUEST_TTL_MINUTES)));

            return [
                ...$summary,
                'node_release_id' => $vps->node_release_id,
                'status' => $expired ? 'unknown' : $status,
                'reason' => $expired ? 'expired' : null,
                'reported_outcome' => $vps->upgrade_outcome,
                'requested_at' => $vps->upgrade_requested_at?->toIso8601String(),
                'completed_at' => $vps->upgrade_completed_at?->toIso8601String(),
            ];
        }

        $transition = $vps->operations()->whereIn('action', ['upgrade_requested', 'upgrade_cancelled'])
            ->where('values_before->upgrade_request_id', $requestId)->latest('id')->first();
        if ($transition === null) {
            return [...$summary, 'status' => 'unknown'];
        }

        $previous = $transition->values_before;

        return [
            ...$summary,
            'node_release_id' => $previous['node_release_id'] ?? null,
            'status' => $transition->action === 'upgrade_cancelled' ? 'cancelled' : 'replaced',
            'reported_outcome' => $previous['upgrade_outcome'] ?? null,
            'requested_at' => $previous['upgrade_requested_at'] ?? null,
            'completed_at' => $previous['upgrade_completed_at'] ?? null,
        ];
    }

    public function issueUpdater(User $actor, Vps $vps): string
    {
        $url = rtrim((string) config('app.url'), '/');
        abort_unless(parse_url($url, PHP_URL_SCHEME) === 'https', 409, '升级器上报需要 HTTPS 站点地址。');
        $token = bin2hex(random_bytes(32));
        $script = $this->scripts->make($vps, $token, $url);

        DB::transaction(function () use ($actor, $vps, $token): void {
            $this->lock($vps);
            $before = $this->snapshot($vps);
            $vps->forceFill([
                'updater_token_hash' => hash('sha256', $token),
                'updater_token_issued_at' => now(),
            ])->save();
            $this->record($actor, $vps, 'updater_issued', $before);
        }, 5);

        return $script;
    }

    private function rateKey(Vps $vps): string
    {
        return 'vps-upgrade:'.$vps->id;
    }

    private function lock(Vps $vps): void
    {
        Vps::query()->whereKey($vps->id)->toBase()->update(['id' => DB::raw('id')]);
        $vps->refresh();
    }

    private function record(User $actor, Vps $vps, string $action, array $before): void
    {
        $vps->operations()->create([
            'actor_id' => $actor->id, 'action' => $action, 'values_before' => $before, 'values_after' => $this->snapshot($vps),
        ]);
    }

    private function snapshot(Vps $vps): array
    {
        return $vps->only([
            'node_release_id', 'upgrade_request_id', 'upgrade_requested_at', 'upgrade_requested_by',
            'upgrade_completed_at', 'upgrade_outcome', 'updater_token_issued_at', 'updater_version',
        ]);
    }
}
