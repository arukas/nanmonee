<?php

namespace App\Subscriptions;

class Mihomo
{
    public function render(array $nodes, string $uuid, string $template, ?string $origin = null): string
    {
        $proxies = array_map(fn (array $node) => match ($node['protocol']) {
            'vless' => [
                'name' => $node['name'], 'type' => 'vless', 'server' => $node['server'], 'port' => $node['port'],
                'uuid' => $uuid, 'flow' => 'xtls-rprx-vision', 'network' => 'tcp',
                'udp' => true, 'packet-encoding' => 'xudp', 'tls' => true,
                'servername' => $node['server_name'], 'client-fingerprint' => 'chrome',
                'reality-opts' => ['public-key' => $node['public_key'], 'short-id' => $node['short_id']],
            ],
            'hysteria2' => [
                'name' => $node['name'], 'type' => 'hysteria2', 'server' => $node['server'], 'port' => $node['port'],
                'password' => $uuid, 'sni' => $node['server_name'], 'skip-cert-verify' => $node['tls_insecure'],
                ...(! isset($node['hysteria2_ports']) ? [] : ['ports' => $node['hysteria2_ports']]),
                ...(! isset($node['hysteria2_obfs_password']) ? [] : ['obfs' => 'salamander', 'obfs-password' => $node['hysteria2_obfs_password']]),
                ...(! isset($node['hysteria2_up_mbps']) ? [] : ['up' => $node['hysteria2_up_mbps'].' Mbps']),
                ...(! isset($node['hysteria2_down_mbps']) ? [] : ['down' => $node['hysteria2_down_mbps'].' Mbps']),
            ],
            'anytls' => [
                'name' => $node['name'], 'type' => 'anytls', 'server' => $node['server'], 'port' => $node['port'],
                'password' => $uuid, 'sni' => $node['server_name'], 'skip-cert-verify' => $node['tls_insecure'], 'udp' => true,
            ],
            'tuic' => [
                'name' => $node['name'], 'type' => 'tuic', 'server' => $node['server'], 'port' => $node['port'],
                'uuid' => $uuid, 'password' => $uuid, 'sni' => $node['server_name'], 'alpn' => ['h3'],
                'skip-cert-verify' => $node['tls_insecure'], 'udp' => true, 'udp-relay-mode' => 'native',
                'congestion-controller' => 'cubic', 'reduce-rtt' => false,
            ],
        }, $nodes);
        // JSON flow values keep node names from becoming YAML syntax.
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

        return strtr($template, [
            '{{nodes}}' => json_encode($proxies, $flags),
            '{{node_names}}' => substr(json_encode(array_column($proxies, 'name'), $flags), 1, -1),
            '{{origin}}' => rtrim($origin ?? (string) config('app.url'), '/'),
        ]);
    }
}
