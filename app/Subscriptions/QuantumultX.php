<?php

namespace App\Subscriptions;

class QuantumultX
{
    public function render(array $nodes, string $uuid, string $template): string
    {
        return strtr($template, [
            '{{nodes}}' => rtrim($this->nodeList($nodes, $uuid), "\n"),
            '{{node_names}}' => implode(', ', array_map($this->tag(...), $nodes)),
        ]);
    }

    public function nodeList(array $nodes, string $uuid): string
    {
        $lines = [];
        foreach ($nodes as $node) {
            $server = $node['server'];
            $host = str_contains($server, ':') ? '['.$server.']' : $server;
            $address = $host.':'.$node['port'];
            $sni = $node['server_name'];
            $options = match ($node['protocol']) {
                'vless' => [
                    'method=none', 'obfs=over-tls', 'obfs-host='.$sni, 'fast-open=false',
                    'reality-base64-pubkey='.$node['public_key'], 'reality-hex-shortid='.$node['short_id'],
                    'vless-flow=xtls-rprx-vision',
                ],
                'hysteria2' => [
                    'tls-host='.$sni, 'tls-verification='.($node['tls_insecure'] ? 'false' : 'true'),
                    ...(! isset($node['hysteria2_ports']) ? [] : ['port-hopping='.$node['hysteria2_ports']]),
                    ...(! isset($node['hysteria2_obfs_password']) ? [] : ['salamander-password='.$node['hysteria2_obfs_password']]),
                    ...(! isset($node['hysteria2_down_mbps']) ? [] : ['download-bandwidth='.$node['hysteria2_down_mbps']]),
                ],
                'anytls' => ['over-tls=true', 'tls-host='.$sni, 'tls-verification='.($node['tls_insecure'] ? 'false' : 'true')],
            };
            $lines[] = implode(', ', [
                $node['protocol'].'='.$address, 'password='.$uuid, ...$options,
                'udp-relay=true', 'tag='.$this->tag($node),
            ]);
        }

        return implode("\n", $lines)."\n";
    }

    private function tag(array $node): string
    {
        return trim(preg_replace('/[\p{C}\p{Z},=#;\[\]]+/u', ' ', $node['name']));
    }
}
