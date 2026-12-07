<?php

namespace Tests\Feature;

use App\Models\NodeRelease;
use App\Services\GitHubReleaseSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GitHubReleaseSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    public function test_it_imports_all_missing_prereleases_across_pages(): void
    {
        $drafts = array_map(fn (int $id): array => $this->release('0.0.'.$id, ['draft' => true]), range(1, 99));
        Http::fake(function (Request $request) use ($drafts): \Illuminate\Http\Client\Response|\GuzzleHttp\Promise\PromiseInterface {
            $url = $request->url();

            return match (true) {
                str_starts_with($url, 'https://api.github.com/repos/arukas/nanmonee-node/releases') && $this->page($request) === 1 => Http::response([...$drafts, $this->release('0.14.1')]),
                str_starts_with($url, 'https://api.github.com/repos/arukas/nanmonee-node/releases') && $this->page($request) === 2 => Http::response([$this->release('0.13.0', ['prerelease' => false])]),
                $url === 'https://github.com/arukas/nanmonee-node/releases/download/node-v0.14.1/SHA256SUMS' => Http::response($this->sums('a', 'b', 'c')),
                $url === 'https://github.com/arukas/nanmonee-node/releases/download/node-v0.13.0/SHA256SUMS' => Http::response($this->sums('d', 'e', 'f')),
                default => $this->fail('Unexpected HTTP request: '.$url),
            };
        });

        $result = app(GitHubReleaseSync::class)->sync();

        $this->assertSame(['0.14.1', '0.13.0'], $result['imported']);
        $this->assertSame([], $result['existing']);
        $this->assertSame([], $result['skipped']);
        $this->assertSame(2, NodeRelease::count());

        $latest = NodeRelease::where('version', '0.14.1')->sole();
        $this->assertSame('https://github.com/arukas/nanmonee-node/releases/download/node-v0.14.1', $latest->download_base);
        $this->assertSame(str_repeat('a', 64), $latest->node_sha256);
        $this->assertSame(str_repeat('c', 64), $latest->updater_sha256);
        $this->assertSame(str_repeat('b', 64), $latest->nodectl_sha256);
        $this->assertTrue($latest->is_active);
        $this->assertSame('GitHub Release node-v0.14.1', $latest->notes);

        $previous = NodeRelease::where('version', '0.13.0')->sole();
        $this->assertSame(str_repeat('d', 64), $previous->node_sha256);
        $this->assertSame(str_repeat('f', 64), $previous->updater_sha256);
        $this->assertSame(str_repeat('e', 64), $previous->nodectl_sha256);
        Http::assertSentCount(4);
    }

    public function test_repeated_sync_is_idempotent_and_preserves_existing_retired_mirrors(): void
    {
        $existing = NodeRelease::create([
            'version' => '0.14.1',
            'download_base' => 'https://mirror.example.test/custom',
            'node_sha256' => str_repeat('1', 64),
            'updater_sha256' => str_repeat('2', 64),
            'nodectl_sha256' => str_repeat('3', 64),
            'notes' => '手工镜像',
            'is_active' => false,
        ]);
        $before = $existing->fresh()->toArray();

        Http::fake(function (Request $request): \Illuminate\Http\Client\Response|\GuzzleHttp\Promise\PromiseInterface {
            $url = $request->url();

            return match (true) {
                str_starts_with($url, 'https://api.github.com/repos/arukas/nanmonee-node/releases') => Http::response([
                    $this->release('0.14.1'),
                    $this->release('0.13.0'),
                ]),
                $url === 'https://github.com/arukas/nanmonee-node/releases/download/node-v0.13.0/SHA256SUMS' => Http::response($this->sums('d', 'e', 'f')),
                default => $this->fail('Unexpected HTTP request: '.$url),
            };
        });

        $first = app(GitHubReleaseSync::class)->sync();
        $second = app(GitHubReleaseSync::class)->sync();

        $this->assertSame(['0.13.0'], $first['imported']);
        $this->assertSame(['0.14.1'], $first['existing']);
        $this->assertSame([], $second['imported']);
        $this->assertSame(['0.14.1', '0.13.0'], $second['existing']);
        $this->assertSame(2, NodeRelease::count());
        $this->assertSame($before, $existing->fresh()->toArray());
        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://github.com/arukas/nanmonee-node/releases/download/node-v0.14.1/SHA256SUMS');
    }

    public function test_drafts_are_ignored_and_invalid_or_incomplete_releases_are_skipped(): void
    {
        Http::fake([
            'https://api.github.com/repos/arukas/nanmonee-node/releases*' => Http::response([
                $this->release('0.15.0', ['draft' => true]),
                $this->release('0.14.1', ['assets' => array_slice($this->release('0.14.1')['assets'], 0, 3)]),
                ['tag_name' => 'node-v0.14', 'draft' => false, 'prerelease' => true, 'assets' => []],
                ['tag_name' => 'unrelated-v0.14.1', 'draft' => false, 'prerelease' => true, 'assets' => []],
            ]),
        ]);

        $result = app(GitHubReleaseSync::class)->sync();

        $this->assertSame([], $result['imported']);
        $this->assertSame(0, NodeRelease::count());
        $this->assertSame(['0.14.1', 'node-v0.14', 'unrelated-v0.14.1'], array_column($result['skipped'], 'version'));
        $this->assertStringContainsString('资产', $result['skipped'][0]['reason']);
        Http::assertSentCount(1);
    }

    #[DataProvider('invalidChecksums')]
    public function test_invalid_checksum_assets_are_skipped(string $body, int $status): void
    {
        Http::fake(function (Request $request) use ($body, $status): \Illuminate\Http\Client\Response|\GuzzleHttp\Promise\PromiseInterface {
            return match (true) {
                str_starts_with($request->url(), 'https://api.github.com/repos/arukas/nanmonee-node/releases') => Http::response([$this->release('0.14.1')]),
                $request->url() === 'https://github.com/arukas/nanmonee-node/releases/download/node-v0.14.1/SHA256SUMS' => Http::response($body, $status),
                default => $this->fail('Unexpected HTTP request: '.$request->url()),
            };
        });

        $result = app(GitHubReleaseSync::class)->sync();

        $this->assertSame([], $result['imported']);
        $this->assertSame('0.14.1', $result['skipped'][0]['version']);
        $this->assertSame(0, NodeRelease::count());
    }

    public static function invalidChecksums(): array
    {
        $valid = str_repeat('a', 64).'  nanmonee-node'."\n"
            .str_repeat('b', 64).'  nanmonee-nodectl'."\n"
            .str_repeat('c', 64).'  nanmonee-node-updater'."\n";

        return [
            'malformed digest' => ["not-a-digest  nanmonee-node\n"
                .str_repeat('b', 64).'  nanmonee-nodectl'."\n"
                .str_repeat('c', 64).'  nanmonee-node-updater'."\n", 200],
            'duplicate required artifact' => [$valid.str_repeat('d', 64)."  nanmonee-node\n", 200],
            'oversized checksum file' => [$valid.str_repeat('x', 65537), 200],
            'download error' => ['', 503],
        ];
    }

    public function test_checksum_connection_failure_is_skipped_without_writes(): void
    {
        Http::fake(function (Request $request): \Illuminate\Http\Client\Response|\GuzzleHttp\Promise\PromiseInterface {
            if (str_starts_with($request->url(), 'https://api.github.com/repos/arukas/nanmonee-node/releases')) {
                return Http::response([$this->release('0.14.1')]);
            }
            if ($request->url() === 'https://github.com/arukas/nanmonee-node/releases/download/node-v0.14.1/SHA256SUMS') {
                throw new ConnectionException('timed out');
            }

            return $this->fail('Unexpected HTTP request: '.$request->url());
        });

        $result = app(GitHubReleaseSync::class)->sync();

        $this->assertSame('0.14.1', $result['skipped'][0]['version']);
        $this->assertSame(0, NodeRelease::count());
    }

    public function test_release_list_http_failure_throws_a_safe_exception_without_writes(): void
    {
        Http::fake(['https://api.github.com/repos/arukas/nanmonee-node/releases*' => Http::response(['message' => 'rate limited'], 429)]);

        try {
            app(GitHubReleaseSync::class)->sync();
            $this->fail('Expected a release-list exception.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('GitHub Releases', $exception->getMessage());
            $this->assertStringContainsString('429', $exception->getMessage());
        }

        $this->assertSame(0, NodeRelease::count());
    }

    public function test_release_list_connection_failure_throws_a_safe_exception_without_writes(): void
    {
        Http::fake(fn (): never => throw new ConnectionException('timed out'));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('无法连接 GitHub Releases');

        try {
            app(GitHubReleaseSync::class)->sync();
        } finally {
            $this->assertSame(0, NodeRelease::count());
        }
    }

    public function test_an_admin_can_sync_from_the_release_page_and_see_the_summary(): void
    {
        $admin = \App\Models\User::factory()->create(['is_admin' => true]);
        $this->signIn($admin);
        $this->fakeSuccessfulSync();

        $this->get(route('releases.index'))
            ->assertOk()
            ->assertSee('https://github.com/arukas/nanmonee-node/releases')
            ->assertSee('action="'.route('releases.sync').'"', false)
            ->assertSee('从 GitHub 同步');

        $this->post(route('releases.sync'))
            ->assertRedirect(route('releases.index'))
            ->assertSessionHas('status', 'GitHub 同步完成：新增 1，已存在 0，跳过 0。');

        $this->get(route('releases.index'))
            ->assertOk()
            ->assertSee('GitHub 同步完成：新增 1，已存在 0，跳过 0。')
            ->assertSee('0.14.1');
    }

    public function test_skipped_release_reasons_are_shown_after_sync(): void
    {
        $this->signIn(\App\Models\User::factory()->create(['is_admin' => true]));
        Http::fake(['https://api.github.com/repos/arukas/nanmonee-node/releases*' => Http::response([
            $this->release('0.14.1', ['assets' => []]),
        ])]);

        $this->post(route('releases.sync'))
            ->assertRedirect(route('releases.index'))
            ->assertSessionHas('status', 'GitHub 同步完成：新增 0，已存在 0，跳过 1。');

        $this->get(route('releases.index'))
            ->assertOk()
            ->assertSee('部分 Release 未同步')
            ->assertSee('0.14.1')
            ->assertSee('缺少必需资产');
    }

    public function test_a_release_list_failure_is_visible_and_writes_nothing(): void
    {
        $this->signIn(\App\Models\User::factory()->create(['is_admin' => true]));
        Http::fake(['https://api.github.com/repos/arukas/nanmonee-node/releases*' => Http::response([], 503)]);

        $this->post(route('releases.sync'))
            ->assertRedirect(route('releases.index'))
            ->assertSessionHasErrors(['github_sync' => '无法读取 GitHub Releases（HTTP 503）。']);

        $this->assertSame(0, NodeRelease::count());
    }

    public function test_sync_requests_have_a_sixty_second_cooldown(): void
    {
        $this->signIn(\App\Models\User::factory()->create(['is_admin' => true]));
        Http::fake(['https://api.github.com/repos/arukas/nanmonee-node/releases*' => Http::response([])]);

        $this->post(route('releases.sync'))->assertSessionHas('status');
        $this->post(route('releases.sync'))->assertSessionHasErrors('github_sync');

        Http::assertSentCount(1);
    }

    public function test_members_and_guests_cannot_sync_releases(): void
    {
        $this->signIn(\App\Models\User::factory()->create(['is_admin' => false]));
        $this->post(route('releases.sync'))->assertForbidden();

        auth()->logout();
        $this->flushSession();
        $this->post(route('releases.sync'))->assertRedirect('/login');
        Http::assertNothingSent();
    }

    private function fakeSuccessfulSync(): void
    {
        Http::fake(function (Request $request): \Illuminate\Http\Client\Response|\GuzzleHttp\Promise\PromiseInterface {
            return match (true) {
                str_starts_with($request->url(), 'https://api.github.com/repos/arukas/nanmonee-node/releases') => Http::response([$this->release('0.14.1')]),
                $request->url() === 'https://github.com/arukas/nanmonee-node/releases/download/node-v0.14.1/SHA256SUMS' => Http::response($this->sums('a', 'b', 'c')),
                default => $this->fail('Unexpected HTTP request: '.$request->url()),
            };
        });
    }

    private function release(string $version, array $overrides = []): array
    {
        $tag = 'node-v'.$version;
        $base = 'https://github.com/arukas/nanmonee-node/releases/download/'.$tag;

        return [
            'tag_name' => $tag,
            'name' => 'nanmonee-node '.$tag,
            'draft' => false,
            'prerelease' => true,
            'html_url' => 'https://github.com/arukas/nanmonee-node/releases/tag/'.$tag,
            'published_at' => '2026-11-30T00:00:00Z',
            'body' => 'CI verified release.',
            'assets' => array_map(fn (string $name): array => [
                'name' => $name,
                'state' => 'uploaded',
                'content_type' => 'application/octet-stream',
                'size' => 123,
                'browser_download_url' => $base.'/'.$name,
            ], ['nanmonee-node', 'nanmonee-nodectl', 'nanmonee-node-updater', 'SHA256SUMS']),
            ...$overrides,
        ];
    }

    private function sums(string $node, string $nodectl, string $updater): string
    {
        return str_repeat($node, 64).'  nanmonee-node'."\n"
            .str_repeat($nodectl, 64).'  nanmonee-nodectl'."\n"
            .str_repeat($updater, 64).'  nanmonee-node-updater'."\n"
            .str_repeat('9', 64)."  build-manifest.json\n";
    }

    private function page(Request $request): int
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return (int) ($query['page'] ?? 1);
    }
}
