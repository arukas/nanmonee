<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Models\User;
use App\Models\Vps;
use App\NodeApi\AuthenticateNode;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NodeCommunicationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-18T09:00:00Z'));
        $this->signIn(User::factory()->admin()->create());
    }

    private int $nextPort = 31443;

    private function node(): Node
    {
        $vps = Vps::query()->orderBy('id')->first() ?? $this->makeVps(['public_address' => 'node.example.com']);
        $this->post(route('nodes.store', $vps), [
            'name' => '通信验收节点', 'protocol' => 'vless',
            'port' => $this->nextPort++, 'server_name' => 'www.apple.com',
            'handshake_address' => 'www.apple.com', 'handshake_port' => 443, 'sort_order' => 0,
            'last_seen_at' => '2099-01-01 00:00:00',
        ])->assertRedirect();
        $node = Node::latest('id')->first();
        $this->assertNull($node->last_seen_at);
        $node->forceFill(['is_active' => true])->save();

        return $node->fresh();
    }

    private function headers(Node $node): array
    {
        return ['Authorization' => 'Bearer '.$node->api_key, 'X-Nanmonee-Node-Id' => (string) $node->id];
    }

    private function handshakePayload(): array
    {
        return ['report_protocol' => 'nanmonee-traffic-v1', 'access_protocol' => 'nanmonee-access-v1',
            'node_backend_protocol' => 'nanmonee-node-v1', 'node_backend_version' => '0.9.0'];
    }

    private function poll(Node $node, string $resource = 'config', array $headers = [])
    {
        return $this->get('https://localhost/api/node/v1/'.$resource, ['Accept' => 'application/json', ...$this->headers($node), ...$headers]);
    }

    public function test_successful_polls_and_304s_update_only_the_authenticated_nodes_communication_time(): void
    {
        $node = $this->node();
        $other = $this->node();
        $before = $node->getRawOriginal();
        foreach (['config', 'users'] as $resource) {
            $this->travel(10)->seconds();
            $etag = $this->poll($node, $resource)->assertOk()->headers->get('ETag');
            $this->assertTrue($node->fresh()->last_seen_at->equalTo(now()));
            $this->travel(10)->seconds();
            $this->poll($node, $resource, ['If-None-Match' => $etag])->assertStatus(304)->assertContent('');
            $this->assertTrue($node->fresh()->last_seen_at->equalTo(now()));
        }
        $after = $node->fresh()->getRawOriginal();
        unset($before['last_seen_at'], $after['last_seen_at']);
        $this->assertSame($before, $after);
        $this->assertNull($other->fresh()->last_seen_at);
        $this->assertDatabaseCount('node_operations', 2);
    }

    public function test_handshake_records_server_time_and_ignores_client_clock_fields(): void
    {
        $node = $this->node();
        $this->postJson('https://localhost/api/node/v1/handshake', [
            ...$this->handshakePayload(), 'last_seen_at' => '2099-01-01', 'timestamp' => 9999999999,
        ], $this->headers($node))->assertOk();
        $this->assertTrue($node->fresh()->last_seen_at->equalTo(now()));
        $this->assertDatabaseCount('node_operations', 1);
    }

    public function test_failed_unauthorized_disabled_and_unsupported_requests_do_not_advance_time(): void
    {
        $node = $this->node();
        $this->poll($node)->assertOk();
        $seen = $node->fresh()->last_seen_at;
        $this->travel(5)->minutes();
        $this->get('https://localhost/api/node/v1/config', [...$this->headers($node), 'Authorization' => 'Bearer '.str_repeat('0', 64)])->assertUnauthorized();
        $this->postJson('https://localhost/api/node/v1/handshake', [], $this->headers($node))->assertStatus(409);
        $this->postJson('https://localhost/api/node/v1/report', [], $this->headers($node))->assertStatus(422);
        $this->poll($node, 'status')->assertNotFound();
        $node->forceFill(['is_active' => false])->save();
        $this->poll($node)->assertForbidden();
        DB::table('nodes')->where('id', $node->id)->update(['is_active' => true]);
        Route::get('api/_test/communication-failure', fn () => response('', 500))->middleware(AuthenticateNode::class);
        $this->get('https://localhost/api/_test/communication-failure', $this->headers($node))->assertStatus(500);
        $this->assertTrue($node->fresh()->last_seen_at->equalTo($seen));
        $this->assertFalse($node->fresh()->hasRecentCommunication());
    }

    public function test_timeout_requires_no_background_task_and_the_next_valid_poll_restores_online_state(): void
    {
        $node = $this->node();
        $this->assertFalse($node->hasRecentCommunication());
        $this->poll($node)->assertOk();
        $this->travel(179)->seconds();
        $this->assertTrue($node->fresh()->hasRecentCommunication());
        $this->travel(1)->seconds();
        $this->assertFalse($node->fresh()->hasRecentCommunication());
        $this->poll($node)->assertOk();
        $this->assertTrue($node->fresh()->hasRecentCommunication());
    }

    public function test_an_older_in_flight_request_cannot_rewind_the_last_successful_communication(): void
    {
        $node = $this->node();
        $newer = now()->addSeconds(45);
        Route::get('api/_test/newer-communication', function () use ($node, $newer) {
            DB::table('nodes')->where('id', $node->id)->update(['last_seen_at' => $newer]);

            return response()->json([]);
        })->middleware(AuthenticateNode::class);
        $this->get('https://localhost/api/_test/newer-communication', $this->headers($node))->assertOk();
        $this->assertTrue($node->fresh()->last_seen_at->equalTo($newer));
    }

    #[DataProvider('revocations')]
    public function test_requests_finishing_after_access_changes_cannot_record_current_communication(array $change): void
    {
        $node = $this->node();
        Route::get('api/_test/revoked-communication', function () use ($node, $change) {
            DB::table('nodes')->where('id', $node->id)->update($change);

            return response()->json([]);
        })->middleware(AuthenticateNode::class);
        $this->get('https://localhost/api/_test/revoked-communication', $this->headers($node))->assertOk();
        $this->assertNull($node->fresh()->last_seen_at);
    }

    public static function revocations(): array
    {
        return [[['is_active' => false]], [['api_key_version' => 2]]];
    }

    public function test_admin_pages_show_all_states_without_writes_and_members_cannot_view_them(): void
    {
        $unseen = $this->node();
        $online = $this->node();
        $offline = $this->node();
        $online->forceFill(['last_seen_at' => now()->subSeconds(179)])->save();
        $offline->forceFill(['last_seen_at' => now()->subSeconds(180)])->save();
        $before = DB::table('nodes')->orderBy('id')->get()->toJson();
        $this->get(route('nodes.index'))->assertOk()->assertSee('未通信')->assertSee('在线（通信）')->assertSee('离线（超时）')
            ->assertSee('最后通信（UTC）')->assertSee('通信在线不代表内核运行或代理可用');
        foreach ([$unseen, $online, $offline] as $node) {
            $this->get(route('nodes.edit', $node))->assertOk()->assertSee('通信状态');
        }
        $this->assertSame($before, DB::table('nodes')->orderBy('id')->get()->toJson());
        $this->signIn(User::factory()->create());
        $this->get(route('nodes.index'))->assertForbidden();
        $this->get(route('nodes.edit', $online))->assertForbidden();
        $this->assertDatabaseCount('node_operations', 3);
    }

    public function test_admin_config_changes_cannot_forge_communication_metadata(): void
    {
        $node = $this->node();
        $this->put(route('nodes.update', $node), [
            ...$node->only(['name', 'connect_address', 'port', 'server_name', 'handshake_address', 'handshake_port', 'sort_order']),
            'protocol' => $node->protocol->value, 'last_seen_at' => '2099-01-01 00:00:00',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull($node->fresh()->last_seen_at);
        $this->assertDatabaseCount('node_operations', 1);
    }
}
