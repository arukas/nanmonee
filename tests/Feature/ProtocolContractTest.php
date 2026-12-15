<?php

namespace Tests\Feature;

use App\Enums\NodeProtocol;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProtocolContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_supported_protocols_have_the_expected_transport_and_security(): void
    {
        $expected = [
            'vless' => ['tcp', true],
            'hysteria2' => ['udp', false],
            'anytls' => ['tcp', false],
            'tuic' => ['udp', false],
        ];

        $this->assertEqualsCanonicalizing(array_keys($expected), array_column(NodeProtocol::cases(), 'value'));

        $vps = $this->makeVps();
        foreach ($expected as $value => [$transport, $reality]) {
            $protocol = NodeProtocol::from($value);
            $this->assertSame($transport, $protocol->transport(), $value);
            $this->assertSame($reality, $protocol->usesReality(), $value);
            $this->assertSame(! $reality, $protocol->usesCertificateFiles(), $value);
            $this->assertSame($transport, $this->makeNode(['protocol' => $protocol], $vps)->transport, $value);
        }
    }
}
