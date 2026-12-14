<?php

namespace App\Subscriptions;

use App\Models\Node;
use App\Models\Vps;
use App\Support\CountryCode;

final class SubscriptionNodeName
{
    public static function format(Node $node, ?string $name = null): string
    {
        $country = self::country($node->vps);
        $prefix = $country === null ? '' : mb_chr(0x1F1E6 + ord($country[0]) - ord('A'))
            .mb_chr(0x1F1E6 + ord($country[1]) - ord('A')).' ';
        $multiplier = rtrim(rtrim($node->traffic_multiplier, '0'), '.');

        return $prefix.($name ?? $node->name).' ['.$multiplier.'x]';
    }

    private static function country(Vps $vps): ?string
    {
        $profile = $vps->network_snapshot['profile']['data'] ?? [];
        foreach ([$vps->country_code, $profile['country_code'] ?? null, $profile['location']['country_code'] ?? null] as $code) {
            if (is_string($code) && in_array(strtoupper($code), CountryCode::ALL, true)) {
                return strtoupper($code);
            }
        }

        $parts = preg_split('/[-_.\s]+/', strtolower(trim($vps->name)));

        return match (end($parts)) {
            'tyo' => 'JP',
            'hkg' => 'HK',
            'sea', 'sjc', 'lax', 'oregon' => 'US',
            default => null,
        };
    }
}
