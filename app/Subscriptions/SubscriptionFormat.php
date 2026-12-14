<?php

namespace App\Subscriptions;

use App\Enums\NodeProtocol;

enum SubscriptionFormat: string
{
    case Mihomo = 'mihomo';
    case SingBox = 'sing-box';
    case QuantumultX = 'qx';
    case V2rayN = 'v2rayn';
    case Shadowrocket = 'shadowrocket';

    private const array MINIMUM_VERSIONS = [
        'mihomo' => '1.19.32', 'sing-box' => '1.14.3', 'qx' => '1.9.0',
        'v2rayn' => '7.14.0', 'shadowrocket' => '2.2.81',
    ];

    public const int QUANTUMULT_X_MINIMUM_BUILD = 965;

    public function label(): string
    {
        return match ($this) {
            self::Mihomo => 'Mihomo',
            self::SingBox => 'sing-box',
            self::QuantumultX => 'Quantumult X',
            self::V2rayN => 'v2rayN',
            self::Shadowrocket => 'Shadowrocket',
        };
    }

    public function minimumVersion(): string
    {
        return self::MINIMUM_VERSIONS[$this->value];
    }

    public function versionLabel(): string
    {
        $build = $this === self::QuantumultX ? ' build '.self::QUANTUMULT_X_MINIMUM_BUILD.'+' : '';

        return 'v'.$this->minimumVersion().$build;
    }

    public function extension(): string
    {
        return match ($this) {
            self::Mihomo => 'yaml',
            self::SingBox => 'json',
            self::QuantumultX => 'conf',
            self::V2rayN, self::Shadowrocket => 'txt',
        };
    }

    public function contentType(): string
    {
        return match ($this) {
            self::Mihomo => 'application/yaml',
            self::SingBox => 'application/json',
            self::QuantumultX, self::V2rayN, self::Shadowrocket => 'text/plain',
        };
    }

    public function supports(NodeProtocol $protocol): bool
    {
        return $this !== self::QuantumultX || in_array($protocol, [NodeProtocol::Vless, NodeProtocol::Hysteria2, NodeProtocol::AnyTls], true);
    }

    public function supportsTemplate(): bool
    {
        return ! in_array($this, [self::V2rayN, self::Shadowrocket], true);
    }

    /**
     * @return list<self>
     */
    public static function templateCases(): array
    {
        return array_values(array_filter(self::cases(), fn (self $format) => $format->supportsTemplate()));
    }

    public function defaultTemplate(): string
    {
        if (! $this->supportsTemplate()) {
            throw new \LogicException($this->value.' does not use a subscription template.');
        }

        return file_get_contents(resource_path('subscriptions/'.$this->value.'.stub'));
    }

    public function render(array $nodes, string $uuid, string $template = ''): string
    {
        return match ($this) {
            self::Mihomo => (new Mihomo())->render($nodes, $uuid, $template),
            self::SingBox => (new SingBox())->render($nodes, $uuid, $template),
            self::QuantumultX => (new QuantumultX())->render($nodes, $uuid, $template),
            self::V2rayN => (new V2rayN())->render($nodes, $uuid),
            self::Shadowrocket => (new Shadowrocket())->render($nodes, $uuid),
        };
    }
}
