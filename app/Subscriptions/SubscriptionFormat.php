<?php

namespace App\Subscriptions;

use App\Enums\NodeProtocol;

enum SubscriptionFormat: string
{
    case Mihomo = 'mihomo';
    case SingBox = 'sing-box';
    case QuantumultX = 'qx';

    private const array MINIMUM_VERSIONS = ['mihomo' => '1.19.32', 'sing-box' => '1.14.3', 'qx' => '1.9.0'];

    public const int QUANTUMULT_X_MINIMUM_BUILD = 965;

    public function label(): string
    {
        return match ($this) {
            self::Mihomo => 'Mihomo',
            self::SingBox => 'sing-box',
            self::QuantumultX => 'Quantumult X',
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
        };
    }

    public function contentType(): string
    {
        return match ($this) {
            self::Mihomo => 'application/yaml',
            self::SingBox => 'application/json',
            self::QuantumultX => 'text/plain',
        };
    }

    public function supports(NodeProtocol $protocol): bool
    {
        return $this !== self::QuantumultX || in_array($protocol, [NodeProtocol::Vless, NodeProtocol::Hysteria2, NodeProtocol::AnyTls], true);
    }

    public function defaultTemplate(): string
    {
        return file_get_contents(resource_path('subscriptions/'.$this->value.'.stub'));
    }

    public function render(array $nodes, string $uuid, string $template): string
    {
        return match ($this) {
            self::Mihomo => (new Mihomo())->render($nodes, $uuid, $template),
            self::SingBox => (new SingBox())->render($nodes, $uuid, $template),
            self::QuantumultX => (new QuantumultX())->render($nodes, $uuid, $template),
        };
    }
}
