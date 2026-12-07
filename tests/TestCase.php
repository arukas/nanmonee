<?php

namespace Tests;

use App\Enums\NodeProtocol;
use App\Models\Node;
use App\Models\User;
use App\Models\Vps;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\Sequences;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Sequences::reset();
    }

    protected function signIn(User $user): static
    {
        return $this->actingAs($user)->withSession(['auth_version' => $user->auth_version]);
    }

    protected function makeVps(array $attributes = []): Vps
    {
        return Vps::forceCreate([
            'name' => '测试 VPS',
            'public_address' => 'node.example.com',
            'notes' => null,
            ...$attributes,
        ])->fresh();
    }

    protected function makeNode(array $attributes = [], ?Vps $vps = null): Node
    {
        $vps ??= $this->makeVps();
        $overrides = $attributes;
        $protocol = $overrides['protocol'] ?? NodeProtocol::Vless;
        $protocol = $protocol instanceof NodeProtocol ? $protocol : NodeProtocol::from((string) $protocol);
        $key = bin2hex(random_bytes(32));
        $pair = sodium_crypto_box_keypair();
        if (! array_key_exists('port', $overrides)) {
            do {
                $port = random_int(20000, 60000);
            } while (Node::query()->where('vps_id', $vps->id)->where('port', $port)->exists());
            $overrides['port'] = $port;
        }
        $data = [
            'vps_id' => $vps->id,
            'name' => '测试节点',
            'protocol' => $protocol->value,
            'port' => $overrides['port'],
            'connect_address' => null,
            'server_name' => 'www.apple.com',
            'handshake_address' => null,
            'handshake_port' => null,
            'reality_private_key' => null,
            'reality_public_key' => null,
            'reality_short_id' => null,
            'tls_certificate_path' => null,
            'tls_private_key_path' => null,
            'sort_order' => 0,
            'is_active' => false,
            'api_key' => $key,
            'api_key_hash' => hash('sha256', $key),
            'api_key_version' => 1,
            'api_key_rotated_at' => now(),
            ...($protocol->usesReality() ? [
                'handshake_address' => 'www.microsoft.com',
                'handshake_port' => 443,
                'reality_private_key' => sodium_bin2base64(sodium_crypto_box_secretkey($pair), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
                'reality_public_key' => sodium_bin2base64(sodium_crypto_box_publickey($pair), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
                'reality_short_id' => bin2hex(random_bytes(8)),
            ] : [
                'tls_certificate_path' => '/etc/nanmonee/tls/fullchain.pem',
                'tls_private_key_path' => '/etc/nanmonee/tls/privkey.pem',
            ]),
            ...$overrides,
        ];
        if (! array_key_exists('api_key_hash', $overrides)) {
            $data['api_key_hash'] = hash('sha256', $data['api_key']);
        }

        return Node::forceCreate($data)->fresh();
    }
}
