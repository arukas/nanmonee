<?php

namespace Tests\Feature;

use App\Models\Node;
use App\Models\Vps;
use App\Subscriptions\SubscriptionNodeName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SubscriptionNodeNameTest extends TestCase
{
    #[DataProvider('locations')]
    public function test_only_known_terminal_locations_supply_a_flag(string $location, string $prefix): void
    {
        $vps = new Vps(['name' => $location]);
        $vps->unlock_snapshot = ['region' => 'JP'];
        $node = new Node(['name' => 'relay-hkg', 'traffic_multiplier' => '100.00']);
        $node->setRelation('vps', $vps);

        $this->assertSame($prefix.'relay-hkg [100x]', SubscriptionNodeName::format($node));
    }

    public static function locations(): array
    {
        return [
            ['gc-TYO', '🇯🇵 '], ['edge-hkg', '🇭🇰 '], ['gcp-oregon', '🇺🇸 '],
            ['dc-sea', '🇺🇸 '], ['dc-sjc', '🇺🇸 '], ['dc-lax', '🇺🇸 '],
            ['oversea', ''], ['tyo-unknown', ''], ['server-hkg01', ''], ['unknown', ''],
        ];
    }

    public function test_override_takes_priority_over_network_profile_and_datacenter_suffix(): void
    {
        $vps = new Vps(['name' => 'dc-sea']);
        $vps->network_snapshot = ['profile' => ['data' => ['country_code' => 'jp']]];
        $node = new Node(['name' => 'relay', 'traffic_multiplier' => '0.01']);
        $node->setRelation('vps', $vps);
        $this->assertSame('🇯🇵 relay [0.01x]', SubscriptionNodeName::format($node));
        $vps->country_code = 'DE';
        $this->assertSame('🇩🇪 relay [0.01x]', SubscriptionNodeName::format($node));
    }
}
