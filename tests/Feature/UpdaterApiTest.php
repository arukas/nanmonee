<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Models\NodeRelease;
use App\Models\Vps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class UpdaterApiTest extends TestCase
{
    use RefreshDatabase;

    private Vps $vps;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->vps = $this->makeVps();
        $this->token = bin2hex(random_bytes(32));
        $this->vps->forceFill([
            'updater_token_hash' => hash('sha256', $this->token),
            'updater_token_issued_at' => now(),
        ])->save();
    }

    public function test_it_reports_noop_when_no_release_is_targeted(): void
    {
        $this->check()->assertOk()->assertJson(['action' => 'noop', 'reason' => 'no_release']);

        $this->assertNotNull($this->vps->refresh()->updater_last_seen_at);
        $this->assertSame('0.11.0', $this->vps->updater_version);
    }

    public function test_it_reports_noop_when_no_request_is_outstanding(): void
    {
        $this->vps->forceFill(['node_release_id' => $this->release()->id])->save();

        $this->check()->assertOk()->assertJson(['action' => 'noop', 'reason' => 'no_request']);
    }

    public function test_it_dispatches_the_targeted_release_with_digests_and_units(): void
    {
        $release = $this->release();
        $node = $this->makeNode(['is_active' => true], $this->vps);
        $this->makeNode(['is_active' => false], $this->vps);
        $other = $this->makeNode(['is_active' => true], $this->vps);
        $this->request($release);

        $response = $this->check(['current_version' => '0.10.0-n1'])->assertOk()->assertJson([
            'action' => 'install',
            'reason' => 'requested',
            'version' => '0.11.0',
        ]);

        $this->assertSame($this->vps->refresh()->upgrade_request_id, $response->json('request_id'));
        $this->assertSame(
            ['https://dl.example.test/nanmonee-node/0.11.0/nanmonee-node', $release->node_sha256],
            [$response->json('artifacts.nanmonee-node.url'), $response->json('artifacts.nanmonee-node.sha256')],
        );
        $this->assertSame([
            'nanmonee-node@'.$node->id.'.service',
            'nanmonee-node@'.$other->id.'.service',
        ], $response->json('restart_units'));
    }

    public function test_inactive_nodes_are_never_included_in_restart_units(): void
    {
        $release = $this->release();
        $this->makeNode(['is_active' => false], $this->vps);
        $this->request($release);

        $this->check(['current_version' => '0.10.0-n1'])
            ->assertOk()
            ->assertJson([
                'action' => 'install',
                'restart_units' => [],
            ]);
    }

    public function test_a_successful_result_closes_the_request(): void
    {
        $release = $this->release();
        $this->request($release);
        $requestId = $this->vps->refresh()->upgrade_request_id;

        $this->check([
            'current_version' => '0.11.0',
            'result' => ['request_id' => $requestId, 'outcome' => 'succeeded', 'installed_version' => '0.11.0'],
        ])->assertOk()->assertJson(['action' => 'noop', 'reason' => 'completed']);

        $vps = $this->vps->refresh();
        $this->assertSame('succeeded', $vps->upgrade_outcome);
        $this->assertNotNull($vps->upgrade_completed_at);
        $this->assertNull($vps->upgrade_error);
    }

    public function test_a_failed_result_is_reported_and_retried(): void
    {
        $release = $this->release();
        $this->request($release);
        $requestId = $this->vps->refresh()->upgrade_request_id;

        $this->check([
            'current_version' => '0.10.0-n1',
            'result' => ['request_id' => $requestId, 'outcome' => 'failed', 'error' => 'digest mismatch'],
        ])->assertOk()->assertJson(['action' => 'install', 'reason' => 'retry']);

        $this->assertSame('failed', $this->vps->refresh()->upgrade_outcome);
        $this->assertSame('digest mismatch', $this->vps->upgrade_error);
    }

    public function test_a_result_for_another_request_is_ignored(): void
    {
        $this->request($this->release());
        $staleRequestId = (string) Str::uuid();

        $this->check([
            'current_version' => '0.10.0-n1',
            'result' => ['request_id' => $staleRequestId, 'outcome' => 'succeeded', 'installed_version' => '0.11.0'],
        ])->assertOk()->assertJson(['action' => 'install']);

        $this->assertNull($this->vps->refresh()->upgrade_outcome);
    }

    public function test_a_host_already_on_the_target_satisfies_the_request(): void
    {
        $this->request($this->release());

        $this->check(['current_version' => '0.11.0'])->assertOk()
            ->assertJson(['action' => 'noop', 'reason' => 'already_running']);

        $this->assertSame('succeeded', $this->vps->refresh()->upgrade_outcome);
    }

    public function test_an_expired_request_is_not_dispatched(): void
    {
        $this->request($this->release());
        $this->vps->forceFill(['upgrade_requested_at' => now()->subHours(3)])->save();

        $this->check(['current_version' => '0.10.0-n1'])->assertOk()->assertJson(['action' => 'noop', 'reason' => 'expired']);
    }

    public function test_a_retired_release_is_not_dispatched(): void
    {
        $release = $this->release();
        $this->request($release);
        $release->forceFill(['is_active' => false])->save();

        $this->check(['current_version' => '0.10.0-n1'])->assertOk()->assertJson(['action' => 'noop', 'reason' => 'no_release']);
    }

    public function test_the_endpoint_requires_the_updater_token(): void
    {
        $this->postJson('https://localhost/api/vps/updater/v1/check', $this->payload())
            ->assertUnauthorized();

        $this->postJson('https://localhost/api/vps/updater/v1/check', $this->payload(), [
            'Authorization' => 'Bearer '.bin2hex(random_bytes(32)),
            'X-Nanmonee-Vps-Id' => (string) $this->vps->id,
        ])->assertUnauthorized();

        // A node key must never be accepted where the updater key is expected.
        $node = $this->makeNode(['is_active' => true], $this->vps);
        $this->postJson('https://localhost/api/vps/updater/v1/check', $this->payload(), [
            'Authorization' => 'Bearer '.$node->api_key,
            'X-Nanmonee-Vps-Id' => (string) $this->vps->id,
        ])->assertUnauthorized();
    }

    public function test_the_identity_cannot_be_borrowed_from_another_vps(): void
    {
        $other = $this->makeVps(['public_address' => 'another-node.example.com']);
        $other->forceFill(['updater_token_hash' => hash('sha256', $this->token)])->save();
        $this->request($this->release(), $other);
        // This VPS has no updater token, so a token minted for the other one must
        // not authenticate here even though its hash matches there.
        $this->vps->forceFill(['updater_token_hash' => null])->save();

        $this->check(['current_version' => '0.10.0-n1'])->assertUnauthorized();
    }

    public function test_the_body_shape_is_enforced(): void
    {
        $this->check(['updater_version' => 'nope'])->assertStatus(422);
        $this->check(['result' => ['request_id' => 'not-a-uuid', 'outcome' => 'succeeded']])->assertStatus(422);
        $this->check(['result' => ['request_id' => (string) Str::uuid(), 'outcome' => 'exploded']])->assertStatus(422);
    }

    public function test_a_query_string_is_refused(): void
    {
        $this->postJson('https://localhost/api/vps/updater/v1/check?debug=1', $this->payload(), $this->headers())
            ->assertUnauthorized();
    }

    private function release(array $overrides = []): NodeRelease
    {
        return NodeRelease::create([
            'version' => '0.11.0',
            'download_base' => 'https://dl.example.test/nanmonee-node/0.11.0',
            'node_sha256' => str_repeat('a', 64),
            'updater_sha256' => str_repeat('b', 64),
            'nodectl_sha256' => str_repeat('c', 64),
            'notes' => '首个上报系统信息的版本',
            'is_active' => true,
            ...$overrides,
        ]);
    }

    private function request(NodeRelease $release, ?Vps $vps = null): void
    {
        $vps ??= $this->vps;
        $vps->forceFill([
            'node_release_id' => $release->id,
            'upgrade_request_id' => (string) Str::uuid(),
            'upgrade_requested_at' => now(),
            'upgrade_outcome' => null,
            'upgrade_completed_at' => null,
        ])->save();
    }

    private function payload(array $overrides = []): array
    {
        return [
            'updater_version' => '0.11.0',
            'current_version' => null,
            'current_release' => null,
            'result' => null,
            ...$overrides,
        ];
    }

    private function headers(): array
    {
        return [
            'Accept' => 'application/json',
            'Authorization' => 'Bearer '.$this->token,
            'X-Nanmonee-Vps-Id' => (string) $this->vps->id,
        ];
    }

    private function check(array $overrides = [])
    {
        return $this->postJson('https://localhost/api/vps/updater/v1/check', $this->payload($overrides), $this->headers());
    }
}
