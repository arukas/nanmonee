<?php

namespace App\Http\Controllers;

use App\Models\NodeRelease;
use App\Models\Vps;
use App\Models\VpsOperation;
use App\Services\GitHubReleaseSync;
use App\Services\VpsUpdaterInstallScript;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Panel-driven agent upgrades for one VPS.
 *
 * The panel only records intent: it stores a target release on the VPS and lets
 * the host's root updater act on it. Nothing here reaches the host, and no
 * privileged operation can be triggered from the node API.
 */
class VpsUpgradeController extends Controller
{
    /** Releases are published rarely; this bounds a stuck form. */
    private const int REQUEST_COOLDOWN_SECONDS = 60;

    public function releases(): View
    {
        return view('releases.index', [
            'releases' => NodeRelease::query()->orderByDesc('version')->orderByDesc('id')->get(),
            'usage' => NodeRelease::query()->withCount('vps')->get()->keyBy('id'),
        ]);
    }

    public function syncReleases(GitHubReleaseSync $sync): RedirectResponse
    {
        try {
            $result = null;
            $attempted = RateLimiter::attempt('github-release-sync', 1, function () use ($sync, &$result): void {
                $result = $sync->sync();
            }, self::REQUEST_COOLDOWN_SECONDS);
        } catch (\RuntimeException $exception) {
            return redirect()->route('releases.index')->withErrors(['github_sync' => $exception->getMessage()]);
        }

        if (! $attempted) {
            return redirect()->route('releases.index')->withErrors(['github_sync' => '刚完成过 GitHub 同步，请一分钟后再试。']);
        }

        return redirect()->route('releases.index')
            ->with('status', sprintf(
                'GitHub 同步完成：新增 %d，已存在 %d，跳过 %d。',
                count($result['imported']),
                count($result['existing']),
                count($result['skipped']),
            ))
            ->with('release_sync_skipped', $result['skipped']);
    }

    public function storeRelease(Request $request): RedirectResponse
    {
        $data = $this->validatedRelease($request);

        // The version is the release identity a host reports; a duplicate would
        // make "which build is this" unanswerable.
        abort_if(NodeRelease::query()->where('version', $data['version'])->exists(), 422, '该版本号已登记。');

        NodeRelease::create($data);

        return redirect()->route('releases.index')->with('status', '已登记版本 '.$data['version'].'。');
    }

    public function updateRelease(Request $request, NodeRelease $nodeRelease): RedirectResponse
    {
        $data = $this->validatedRelease($request);
        abort_if(NodeRelease::query()->where('version', $data['version'])->whereKeyNot($nodeRelease->id)->exists(), 422, '该版本号已登记。');

        $nodeRelease->update($data);

        return redirect()->route('releases.index')->with('status', '版本 '.$data['version'].' 已更新。');
    }

    public function retire(NodeRelease $nodeRelease): RedirectResponse
    {
        abort_unless($nodeRelease->is_active, 409, '已停用的版本不能指定为目标。');
        abort_if($nodeRelease->vps()->exists(), 409, '仍有 VPS 指向该版本。');

        $nodeRelease->update(['is_active' => false]);

        return redirect()->route('releases.index')->with('status', '版本 '.$nodeRelease->version.' 已停用，不能再指定为新目标。');
    }

    public function request(Request $request, Vps $vps): RedirectResponse
    {
        abort_unless($vps->is_active, 409, '该 VPS 已停用，请先启用后再提交升级。');

        // The form posts an id as a string; `integer:strict` then rejects a value
        // that is otherwise valid. Normalize before validating so a mistyped id
        // becomes false and still fails the rule.
        $request->merge([
            'node_release_id' => filter_var($request->input('node_release_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]),
        ]);
        $data = $request->validate([
            'node_release_id' => ['required', 'integer:strict', Rule::exists('node_releases', 'id')->where('is_active', true)],
        ]);

        $queued = RateLimiter::attempt('vps-upgrade:'.$vps->id, 1, function () use ($request, $vps, $data): void {
            DB::transaction(function () use ($request, $vps, $data): void {
                DB::table('vps')->where('id', $vps->id)->update(['id' => DB::raw('id')]);
                $vps->refresh();
                abort_unless($vps->is_active, 409, '该 VPS 已停用，请先启用后再提交升级。');
                $before = $this->snapshot($vps);

                $vps->forceFill([
                    'node_release_id' => $data['node_release_id'],
                    'upgrade_request_id' => (string) Str::uuid(),
                    'upgrade_requested_at' => now(),
                    'upgrade_requested_by' => $request->user()->id,
                    'upgrade_completed_at' => null,
                    'upgrade_outcome' => null,
                    'upgrade_error' => null,
                ])->save();

                VpsOperation::create([
                    'vps_id' => $vps->id,
                    'actor_id' => $request->user()->id,
                    'action' => 'upgrade_requested',
                    'values_before' => $before,
                    'values_after' => $this->snapshot($vps),
                ]);
            }, 5);
        }, self::REQUEST_COOLDOWN_SECONDS);

        return redirect(route('vps.show', $vps).'#upgrade')->with('status', $queued
            ? '已登记升级目标；VPS 上的定时器会在几分钟内执行并回传结果。'
            : '刚提交过升级请求，请等待一分钟后再试。');
    }

    public function cancel(Request $request, Vps $vps): RedirectResponse
    {
        DB::transaction(function () use ($request, $vps): void {
            DB::table('vps')->where('id', $vps->id)->update(['id' => DB::raw('id')]);
            $vps->refresh();
            // Nothing to cancel once the updater has reported: the result is
            // history, and clearing it would hide what actually happened.
            abort_if($vps->upgrade_request_id === null || $vps->upgrade_outcome !== null, 409, '没有可撤销的升级请求。');
            $before = $this->snapshot($vps);
            $vps->forceFill([
                'upgrade_request_id' => null,
                'upgrade_requested_at' => null,
                'upgrade_requested_by' => null,
            ])->save();
            VpsOperation::create([
                'vps_id' => $vps->id,
                'actor_id' => $request->user()->id,
                'action' => 'upgrade_cancelled',
                'values_before' => $before,
                'values_after' => $this->snapshot($vps),
            ]);
        }, 5);

        return redirect(route('vps.show', $vps).'#upgrade')->with('status', '已撤销尚未执行的升级请求。');
    }

    public function installScript(Request $request, Vps $vps, VpsUpdaterInstallScript $scripts): Response
    {
        $url = rtrim((string) config('app.url'), '/');
        abort_unless(parse_url($url, PHP_URL_SCHEME) === 'https', 409, '升级器上报需要 HTTPS 站点地址。');

        $token = bin2hex(random_bytes(32));
        $script = $scripts->make($vps, $token, $url);

        DB::transaction(function () use ($request, $vps, $token): void {
            $before = $this->snapshot($vps);
            $vps->forceFill([
                'updater_token_hash' => hash('sha256', $token),
                'updater_token_issued_at' => now(),
            ])->save();
            VpsOperation::create([
                'vps_id' => $vps->id,
                'actor_id' => $request->user()->id,
                'action' => 'updater_issued',
                'values_before' => $before,
                'values_after' => $this->snapshot($vps),
            ]);
        }, 5);

        return response($script, 200, [
            'Content-Type' => 'text/x-shellscript; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="vps-'.$vps->id.'-updater-install.sh"',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedRelease(Request $request): array
    {
        // CI publishes every node release as `node-v<version>` assets of the
        // node repository, so the download directory is derivable. Only a build
        // that lives elsewhere needs the field filled in by hand. A version the
        // pattern rejects is left alone: the version rule is the one that should
        // report it, not a URL built from an unusable tag.
        $version = $request->input('version');
        if (blank($request->input('download_base'))
            && is_string($version)
            && preg_match(NodeRelease::VERSION_PATTERN, $version) === 1) {
            $request->merge(['download_base' => NodeRelease::githubDownloadBase($version)]);
        }

        $data = $request->validate([
            'version' => ['required', 'string', 'max:32', 'regex:'.NodeRelease::VERSION_PATTERN],
            'download_base' => ['required', 'string', 'max:255', 'url', 'starts_with:https://'],
            'node_sha256' => ['required', 'string', 'size:64', 'regex:/^[0-9a-f]{64}$/'],
            'updater_sha256' => ['required', 'string', 'size:64', 'regex:/^[0-9a-f]{64}$/'],
            'nodectl_sha256' => ['required', 'string', 'size:64', 'regex:/^[0-9a-f]{64}$/'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);
        $data['download_base'] = rtrim($data['download_base'], '/');
        $data['is_active'] = true;

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(Vps $vps): array
    {
        return $vps->only([
            'node_release_id', 'upgrade_request_id', 'upgrade_requested_at', 'upgrade_requested_by',
            'upgrade_completed_at', 'upgrade_outcome', 'upgrade_error',
            'updater_token_issued_at', 'updater_version',
        ]);
    }
}
