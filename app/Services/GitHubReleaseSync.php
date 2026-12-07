<?php

namespace App\Services;

use App\Models\NodeRelease;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GitHubReleaseSync
{
    private const int PER_PAGE = 100;

    private const int CHECKSUM_MAX_BYTES = 65536;

    private const array REQUIRED_ASSETS = [
        'nanmonee-node',
        'nanmonee-node-updater',
        'nanmonee-nodectl',
        'SHA256SUMS',
    ];

    private const array DIGEST_FIELDS = [
        'nanmonee-node' => 'node_sha256',
        'nanmonee-node-updater' => 'updater_sha256',
        'nanmonee-nodectl' => 'nodectl_sha256',
    ];

    public function sync(): array
    {
        $result = ['imported' => [], 'existing' => [], 'skipped' => []];
        $known = array_fill_keys(NodeRelease::query()->pluck('version')->all(), true);
        $candidates = [];

        foreach ($this->releases() as $release) {
            if (! is_array($release)) {
                continue;
            }
            if (($release['draft'] ?? false) === true) {
                continue;
            }

            $tag = $release['tag_name'] ?? null;
            $version = $this->version(is_string($tag) ? $tag : null);
            if ($version === null) {
                $result['skipped'][] = [
                    'version' => is_string($tag) && $tag !== '' ? $tag : '未知 Tag',
                    'reason' => 'Tag 不符合 node-v 版本格式。',
                ];

                continue;
            }
            if (isset($known[$version])) {
                $result['existing'][] = $version;

                continue;
            }
            $known[$version] = true;

            try {
                $this->checkAssets($release['assets'] ?? null);
                $digests = $this->digests($version);
            } catch (RuntimeException $exception) {
                $result['skipped'][] = ['version' => $version, 'reason' => $exception->getMessage()];

                continue;
            }

            $candidates[] = [
                'version' => $version,
                'download_base' => NodeRelease::githubDownloadBase($version),
                ...$digests,
                'notes' => 'GitHub Release node-v'.$version,
                'is_active' => true,
            ];
        }

        DB::transaction(function () use ($candidates, &$result): void {
            foreach ($candidates as $candidate) {
                if (NodeRelease::query()->where('version', $candidate['version'])->exists()) {
                    $result['existing'][] = $candidate['version'];

                    continue;
                }

                NodeRelease::create($candidate);
                $result['imported'][] = $candidate['version'];
            }
        });

        return $result;
    }

    private function releases(): iterable
    {
        $page = 1;

        do {
            try {
                $response = $this->http()->acceptJson()->withoutRedirecting()->get(
                    NodeRelease::githubApiUrl(),
                    ['per_page' => self::PER_PAGE, 'page' => $page],
                );
            } catch (ConnectionException) {
                throw new RuntimeException('无法连接 GitHub Releases。');
            }

            if (! $response->successful()) {
                throw new RuntimeException('无法读取 GitHub Releases（HTTP '.$response->status().'）。');
            }

            $releases = $response->json();
            if (! is_array($releases) || ! array_is_list($releases)) {
                throw new RuntimeException('GitHub Releases 返回了无法识别的数据。');
            }

            yield from $releases;
            $count = count($releases);
            $page++;
        } while ($count === self::PER_PAGE);
    }

    private function version(?string $tag): ?string
    {
        $prefix = (string) config('node-release.github.tag_prefix');
        if ($tag === null || ! str_starts_with($tag, $prefix)) {
            return null;
        }

        $version = substr($tag, strlen($prefix));

        return preg_match(NodeRelease::VERSION_PATTERN, $version) === 1 ? $version : null;
    }

    private function checkAssets(mixed $assets): void
    {
        $names = [];
        foreach (is_array($assets) ? $assets : [] as $asset) {
            if (is_array($asset) && is_string($asset['name'] ?? null)) {
                $names[$asset['name']] = true;
            }
        }

        $missing = array_values(array_diff(self::REQUIRED_ASSETS, array_keys($names)));
        if ($missing !== []) {
            throw new RuntimeException('缺少必需资产：'.implode('、', $missing).'。');
        }
    }

    private function digests(string $version): array
    {
        try {
            $response = $this->http()->withOptions(['stream' => true])->get(
                NodeRelease::githubDownloadBase($version).'/SHA256SUMS',
            );
        } catch (ConnectionException) {
            throw new RuntimeException('无法下载 SHA256SUMS。');
        }

        if (! $response->successful()) {
            throw new RuntimeException('SHA256SUMS 下载失败（HTTP '.$response->status().'）。');
        }

        $stream = $response->toPsrResponse()->getBody();
        $body = '';
        while (! $stream->eof()) {
            $chunk = $stream->read(8192);
            if ($chunk === '') {
                break;
            }
            $body .= $chunk;
            if (strlen($body) > self::CHECKSUM_MAX_BYTES) {
                throw new RuntimeException('SHA256SUMS 超过 64 KiB 上限。');
            }
        }
        if (! $stream->eof()) {
            throw new RuntimeException('SHA256SUMS 读取不完整。');
        }

        $digests = [];
        foreach (preg_split('/\r\n|\r|\n/', $body) ?: [] as $line) {
            if (preg_match('/^([0-9a-f]{64})  (\S+)$/D', $line, $matches) !== 1) {
                continue;
            }
            [$hash, $name] = [$matches[1], $matches[2]];
            if (! isset(self::DIGEST_FIELDS[$name])) {
                continue;
            }
            if (isset($digests[$name])) {
                throw new RuntimeException('SHA256SUMS 包含重复产物：'.$name.'。');
            }
            $digests[$name] = $hash;
        }

        $missing = array_values(array_diff(array_keys(self::DIGEST_FIELDS), array_keys($digests)));
        if ($missing !== []) {
            throw new RuntimeException('SHA256SUMS 缺少有效摘要：'.implode('、', $missing).'。');
        }

        return array_combine(
            array_map(fn (string $name): string => self::DIGEST_FIELDS[$name], array_keys(self::DIGEST_FIELDS)),
            array_map(fn (string $name): string => $digests[$name], array_keys(self::DIGEST_FIELDS)),
        );
    }

    private function http(): PendingRequest
    {
        return Http::withUserAgent('nanmonee-release-sync')->connectTimeout(5)->timeout(15);
    }
}
