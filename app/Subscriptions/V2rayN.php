<?php

namespace App\Subscriptions;

class V2rayN
{
    public function render(array $nodes, string $uuid): string
    {
        return base64_encode($this->nodeList($nodes, $uuid));
    }

    public function nodeList(array $nodes, string $uuid): string
    {
        $lines = [];
        $encodedUuid = rawurlencode($uuid);

        foreach ($nodes as $node) {
            $server = $node['server'];
            $host = str_contains($server, ':') ? '['.$server.']' : $server;
            $address = $host.':'.$node['port'];
            $remark = rawurlencode($node['name']);

            $lines[] = match ($node['protocol']) {
                'vless' => 'vless://'.$encodedUuid.'@'.$address.'?'.$this->query([
                    'encryption' => 'none',
                    'flow' => 'xtls-rprx-vision',
                    'security' => 'reality',
                    'sni' => $node['server_name'],
                    'fp' => 'chrome',
                    'pbk' => $node['public_key'],
                    'sid' => $node['short_id'],
                    'type' => 'tcp',
                ]).'#'.$remark,
                'hysteria2' => 'hysteria2://'.$encodedUuid.'@'.$address.'?'.$this->query([
                    'sni' => $node['server_name'],
                    'insecure' => $node['tls_insecure'] ? '1' : '0',
                    ...(! isset($node['hysteria2_ports']) ? [] : ['mport' => $node['hysteria2_ports']]),
                    ...(! isset($node['hysteria2_obfs_password']) ? [] : [
                        'obfs' => 'salamander',
                        'obfs-password' => $node['hysteria2_obfs_password'],
                    ]),
                ]).'#'.$remark,
                'anytls' => 'anytls://'.$encodedUuid.'@'.$address.'?'.$this->query([
                    'sni' => $node['server_name'],
                    'insecure' => $node['tls_insecure'] ? '1' : '0',
                ]).'#'.$remark,
                'tuic' => 'tuic://'.$encodedUuid.':'.$encodedUuid.'@'.$address.'?'.$this->query([
                    'sni' => $node['server_name'],
                    'alpn' => 'h3',
                    'congestion_control' => 'cubic',
                    'udp_relay_mode' => 'native',
                    'allow_insecure' => $node['tls_insecure'] ? '1' : '0',
                ]).'#'.$remark,
            };
        }

        return implode("\n", $lines);
    }

    private function query(array $parameters): string
    {
        return http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }
}
