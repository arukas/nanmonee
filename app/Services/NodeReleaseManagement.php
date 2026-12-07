<?php

namespace App\Services;

use App\Models\NodeRelease;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;

class NodeReleaseManagement
{
    private const string SYNC_RATE_KEY = 'github-release-sync';

    public function __construct(private GitHubReleaseSync $github)
    {
    }

    public function listing(): Builder
    {
        return NodeRelease::query()->withCount('vps')->orderByDesc('version')->orderByDesc('id');
    }

    public function sync(): array|false
    {
        return RateLimiter::attempt(self::SYNC_RATE_KEY, 1, $this->github->sync(...), 60);
    }

    public function syncRetryAfter(): int
    {
        return RateLimiter::availableIn(self::SYNC_RATE_KEY);
    }

    public function save(NodeRelease $release, array $fields): NodeRelease
    {
        $data = $this->validated($fields);
        abort_if(NodeRelease::query()->where('version', $data['version'])
            ->when($release->exists, fn ($query) => $query->whereKeyNot($release->id))->exists(), 422, '该版本号已登记。');

        try {
            $release->fill($data)->save();
        } catch (UniqueConstraintViolationException) {
            abort(422, '该版本号已登记。');
        }

        return $release;
    }

    public function retire(NodeRelease $release): void
    {
        DB::transaction(function () use ($release): void {
            NodeRelease::query()->whereKey($release->id)->toBase()->update(['id' => DB::raw('id')]);
            $release->refresh();
            abort_unless($release->is_active, 409, '已停用的版本不能指定为目标。');
            abort_if($release->vps()->exists(), 409, '仍有 VPS 指向该版本。');

            $release->update(['is_active' => false]);
        }, 5);
    }

    private function validated(array $fields): array
    {
        $version = $fields['version'] ?? null;
        if (blank($fields['download_base'] ?? null)
            && is_string($version)
            && preg_match(NodeRelease::VERSION_PATTERN, $version) === 1) {
            $fields['download_base'] = NodeRelease::githubDownloadBase($version);
        }

        $data = Validator::validate($fields, [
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
}
