<?php

namespace Tests\Feature;

use App\Enums\NodeProtocol;
use App\Models\Node;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NodePortConstraintTest extends TestCase
{
    use RefreshDatabase;

    private function payload(NodeProtocol $protocol, int $port, array $overrides = []): array
    {
        $protocolFields = $protocol->usesReality()
            ? ['handshake_address' => 'www.microsoft.com', 'handshake_port' => 443]
            : ['tls_certificate_path' => '/etc/nanmonee/tls/fullchain.pem', 'tls_private_key_path' => '/etc/nanmonee/tls/privkey.pem'];

        return [...[
            'name' => $protocol->value.' 节点', 'protocol' => $protocol->value, 'port' => $port,
            'server_name' => 'www.microsoft.com', ...$protocolFields, 'sort_order' => 0,
        ], ...$overrides];
    }

    public function test_port_occupancy_is_scoped_by_vps_and_transport_and_inactive_nodes_keep_their_port(): void
    {
        $vps = $this->makeVps();
        $other = $this->makeVps(['public_address' => 'other.example.com']);
        $this->signIn(User::factory()->admin()->create());

        $this->post(route('nodes.store', $vps), $this->payload(NodeProtocol::Vless, 443))->assertRedirect();
        $vless = Node::sole();
        $this->post(route('nodes.store', $vps), $this->payload(NodeProtocol::Vless, 443))->assertSessionHasErrors('port');
        $this->assertDatabaseCount('nodes', 1);

        // Same number on the other transport and on another VPS is allowed.
        $this->post(route('nodes.store', $vps), $this->payload(NodeProtocol::Hysteria2, 443))->assertRedirect();
        $this->post(route('nodes.store', $other), $this->payload(NodeProtocol::Vless, 443))->assertRedirect();
        $this->assertDatabaseCount('nodes', 3);
        $this->assertSame(['tcp', 'udp', 'tcp'], Node::orderBy('id')->pluck('transport')->all());

        // Disabling keeps the port reserved for a later re-enable.
        $vless->forceFill(['is_active' => true])->save();
        $this->post(route('nodes.store', $vps), $this->payload(NodeProtocol::Vless, 443))->assertSessionHasErrors('port');
        $this->patch(route('nodes.status', $vless), ['is_active' => false])->assertRedirect();
        $this->post(route('nodes.store', $vps), $this->payload(NodeProtocol::Vless, 443))->assertSessionHasErrors('port');
    }

    public function test_port_boundaries_and_moving_a_node_respect_occupancy(): void
    {
        $vps = $this->makeVps();
        $this->signIn(User::factory()->admin()->create());
        $this->post(route('nodes.store', $vps), $this->payload(NodeProtocol::Vless, 1))->assertRedirect();
        $this->post(route('nodes.store', $vps), $this->payload(NodeProtocol::Vless, 65535))->assertRedirect();
        $this->assertSame([1, 65535], Node::orderBy('id')->pluck('port')->all());

        $node = Node::where('port', 65535)->sole();
        $this->put(route('nodes.update', $node), $this->payload(NodeProtocol::Vless, 1))->assertSessionHasErrors('port');
        $this->assertSame(65535, $node->fresh()->port);
        $this->put(route('nodes.update', $node), $this->payload(NodeProtocol::Vless, 443))->assertRedirect();
        $this->assertSame(443, $node->fresh()->port);
    }

    public function test_database_unique_index_rejects_a_racing_duplicate_even_without_the_application_check(): void
    {
        $vps = $this->makeVps();
        $this->makeNode(['port' => 443], $vps);

        try {
            DB::transaction(fn () => Node::forceCreate([
                'vps_id' => $vps->id, 'name' => '并发节点', 'protocol' => 'vless', 'port' => 443,
                'server_name' => 'www.microsoft.com', 'handshake_address' => 'www.microsoft.com', 'handshake_port' => 443,
                'reality_private_key' => 'private', 'reality_public_key' => 'public', 'reality_short_id' => 'short',
                'sort_order' => 0, 'is_active' => false, 'api_key' => 'key', 'api_key_hash' => hash('sha256', 'key'),
                'api_key_version' => 1, 'api_key_rotated_at' => now(),
            ]));
            $this->fail('The database must reject a duplicate transport port.');
        } catch (QueryException $exception) {
            $this->assertMatchesRegularExpression('/UNIQUE constraint failed|duplicate key value violates unique constraint/i', $exception->getMessage());
        }
        $this->assertDatabaseCount('nodes', 1);
    }

    public function test_database_checks_reject_invalid_rows_bypassing_the_form_request(): void
    {
        $vps = $this->makeVps();
        $valid = [
            'vps_id' => $vps->id, 'name' => '检查节点', 'protocol' => 'vless', 'port' => 443,
            'server_name' => 'www.microsoft.com', 'handshake_address' => 'www.microsoft.com', 'handshake_port' => 443,
            'reality_private_key' => 'private', 'reality_public_key' => 'public', 'reality_short_id' => 'short',
            'sort_order' => 0, 'is_active' => false, 'api_key' => 'key', 'api_key_hash' => hash('sha256', 'key'),
            'api_key_version' => 1, 'api_key_rotated_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ];
        foreach ([
            ['protocol', 'bogus'],
            ['port', 0],
            ['port', 65536],
            ['handshake_address', null],
            ['tls_certificate_path', '/etc/nanmonee/tls/fullchain.pem'],
            ['api_key_version', 0],
            ['sort_order', -1],
        ] as [$field, $value]) {
            try {
                DB::transaction(fn () => DB::table('nodes')->insert([...$valid, $field => $value]));
                $this->fail("The database must reject {$field}.");
            } catch (QueryException $exception) {
                $this->assertMatchesRegularExpression('/CHECK constraint failed|NOT NULL constraint failed|UNIQUE constraint failed|violates check constraint|violates not-null constraint|violates unique constraint/i', $exception->getMessage());
            }
        }

        try {
            DB::transaction(fn () => DB::table('nodes')->insert([...$valid, 'transport' => 'udp']));
            $this->fail('The generated transport column must not be writable.');
        } catch (QueryException $exception) {
            $this->assertMatchesRegularExpression('/generated|cannot insert/i', $exception->getMessage());
        }

        $this->assertDatabaseCount('nodes', 0);
    }
}
