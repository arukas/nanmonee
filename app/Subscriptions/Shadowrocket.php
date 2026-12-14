<?php

namespace App\Subscriptions;

final class Shadowrocket
{
    public function render(array $nodes, string $uuid): string
    {
        $lines = [];
        foreach ($nodes as $node) {
            $host = $node['server'];
            $address = (str_contains($host, ':') ? '['.$host.']' : $host).':'.$node['port'];
            $sni = $node['server_name'];
            $insecure = (int) $node['tls_insecure'];

            // Shadowrocket packs VLESS credentials and the endpoint together, with the name in remark.
            if ($node['protocol'] === 'vless') {
                $lines[] = 'vless://'.base64_encode('auto:'.$uuid.'@'.$address).'?'.$this->query([
                    'tls' => 1, 'xtls' => 2, 'sni' => $sni, 'fp' => 'chrome',
                    'pbk' => $node['public_key'], 'sid' => $node['short_id'], 'remark' => $node['name'],
                ]);
                continue;
            }

            $line = match ($node['protocol']) {
                'hysteria2' => 'hysteria2://'.$uuid.'@'.$address.'?'.$this->query([
                    'peer' => $sni, 'insecure' => $insecure,
                    'mport' => $node['hysteria2_ports'] ?? null,
                    'upmbps' => $node['hysteria2_up_mbps'] ?? null,
                    'downmbps' => $node['hysteria2_down_mbps'] ?? null,
                    ...(! isset($node['hysteria2_obfs_password']) ? [] : [
                        'obfs' => 'salamander', 'obfs-password' => $node['hysteria2_obfs_password'],
                    ]),
                ]),
                'anytls' => 'anytls://'.$uuid.'@'.$address.'?'.$this->query([
                    'sni' => $sni, 'insecure' => $insecure,
                ]),
                'tuic' => 'tuic://'.$address.'?'.$this->query([
                    'uuid' => $uuid, 'password' => $uuid, 'sni' => $sni, 'insecure' => $insecure,
                    'alpn' => 'h3', 'congestion_control' => 'cubic',
                ]),
            };
            $lines[] = $line.'#'.rawurlencode($node['name']);
        }

        return base64_encode(implode("\r\n", $lines));
    }

    private function query(array $parameters): string
    {
        return http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }
}
