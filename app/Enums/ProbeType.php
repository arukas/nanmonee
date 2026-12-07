<?php

namespace App\Enums;

/**
 * What the node dials when measuring one probe target.
 *
 * The node owns the actual dialling; the panel only validates and stores the
 * configured value so every node measures the same thing.
 */
enum ProbeType: string
{
    case Icmp = 'icmp';
    case Tcp = 'tcp';
    case Http = 'http';
    case Https = 'https';

    public function label(): string
    {
        return match ($this) {
            self::Icmp => 'ICMP',
            self::Tcp => 'TCP',
            self::Http => 'HTTP',
            self::Https => 'HTTPS',
        };
    }

    /**
     * ICMP takes a bare host; the others dial a host with an implied port.
     */
    public function needsPort(): bool
    {
        return $this !== self::Icmp;
    }

    public function defaultPort(): ?int
    {
        return match ($this) {
            self::Icmp => null,
            self::Tcp => 443,
            self::Http => 80,
            self::Https => 443,
        };
    }
}
