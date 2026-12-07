<?php

namespace App\Services;

use App\Enums\NodeProtocol;
use App\Models\Node;
use App\NodeApi\BootstrapConfig;

class NodeDeployment
{
    public function __construct(private BootstrapConfig $bootstrap, private NodeInstallScript $scripts)
    {
    }

    public function details(Node $node): array
    {
        return [
            'panelUrl' => $this->panelUrl(),
            'protocol' => $this->protocol($node),
            'configPath' => '/etc/nanmonee-node/nodes/'.$node->id.'.json',
            'statePath' => BootstrapConfig::dataDir($node),
            'unit' => 'nanmonee-node@'.$node->id.'.service',
        ];
    }

    public function script(Node $node): string
    {
        abort_unless($node->api_key, 409);
        $this->protocol($node);

        return $this->scripts->make($node, $this->panelUrl());
    }

    public function config(Node $node): array
    {
        abort_unless($node->api_key, 409);
        $this->protocol($node);

        return $this->bootstrap->make($node, $this->panelUrl());
    }

    private function panelUrl(): string
    {
        $url = rtrim(config('app.url'), '/');
        abort_unless(parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($url, PHP_URL_HOST)
            && ! parse_url($url, PHP_URL_USER) && ! parse_url($url, PHP_URL_QUERY) && ! parse_url($url, PHP_URL_FRAGMENT), 409);

        return $url;
    }

    private function protocol(Node $node): NodeProtocol
    {
        $protocol = NodeProtocol::tryFrom((string) $node->getRawOriginal('protocol'));
        abort_unless($protocol, 409);

        return $protocol;
    }
}
