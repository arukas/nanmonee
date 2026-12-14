<?php

namespace App\Subscriptions;

final readonly class AutoSubscription
{
    private function __construct(public SubscriptionFormat $format, public ?string $channel = null)
    {
    }

    public static function detect(?string $agent): self
    {
        $client = strtolower(urldecode($agent ?? ''));

        return match (true) {
            preg_match('/sub-?store/', $client) === 1 => new self(SubscriptionFormat::Mihomo, 'sub-store'),
            str_contains($client, 'shadowrocket') => new self(SubscriptionFormat::Shadowrocket),
            preg_match('/quantumult[ -]?x|quanx|\bqx\b/', $client) === 1 => new self(SubscriptionFormat::QuantumultX),
            preg_match('/sing-?box|hiddify|\bsf[mai]\b/', $client) === 1 => new self(SubscriptionFormat::SingBox),
            preg_match('/mihomo|clash/', $client) === 1 => new self(SubscriptionFormat::Mihomo),
            default => new self(SubscriptionFormat::V2rayN),
        };
    }

    public function logFormat(): string
    {
        return $this->channel ?? ($this->format === SubscriptionFormat::QuantumultX ? 'qx-nodes' : $this->format->value);
    }
}
