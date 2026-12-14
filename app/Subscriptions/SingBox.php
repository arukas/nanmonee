<?php

namespace App\Subscriptions;

class SingBox
{
    public function render(array $nodes, string $uuid, string $template): string
    {
        $outbounds = array_map(fn (array $node) => match ($node['protocol']) {
            'vless' => [
                'type' => 'vless', 'tag' => $node['name'], 'server' => $node['server'], 'server_port' => $node['port'],
                'uuid' => $uuid, 'flow' => 'xtls-rprx-vision', 'packet_encoding' => 'xudp',
                'tls' => [
                    'enabled' => true, 'server_name' => $node['server_name'],
                    'utls' => ['enabled' => true, 'fingerprint' => 'chrome'],
                    'reality' => ['enabled' => true, 'public_key' => $node['public_key'], 'short_id' => $node['short_id']],
                ],
            ],
            'hysteria2' => [
                'type' => 'hysteria2', 'tag' => $node['name'], 'server' => $node['server'],
                ...(isset($node['hysteria2_ports']) ? ['server_ports' => [str_replace('-', ':', $node['hysteria2_ports'])]] : ['server_port' => $node['port']]),
                'password' => $uuid, 'tls' => ['enabled' => true, 'server_name' => $node['server_name'], ...($node['tls_insecure'] ? ['insecure' => true] : [])],
                ...(! isset($node['hysteria2_obfs_password']) ? [] : ['obfs' => ['type' => 'salamander', 'password' => $node['hysteria2_obfs_password']]]),
                ...(! isset($node['hysteria2_up_mbps']) ? [] : ['up_mbps' => $node['hysteria2_up_mbps']]),
                ...(! isset($node['hysteria2_down_mbps']) ? [] : ['down_mbps' => $node['hysteria2_down_mbps']]),
            ],
            'anytls' => [
                'type' => $node['protocol'], 'tag' => $node['name'], 'server' => $node['server'], 'server_port' => $node['port'],
                'password' => $uuid, 'tls' => ['enabled' => true, 'server_name' => $node['server_name'], ...($node['tls_insecure'] ? ['insecure' => true] : [])],
            ],
            'tuic' => [
                'type' => 'tuic', 'tag' => $node['name'], 'server' => $node['server'], 'server_port' => $node['port'],
                'uuid' => $uuid, 'password' => $uuid, 'congestion_control' => 'cubic',
                'udp_relay_mode' => 'native', 'zero_rtt_handshake' => false,
                'tls' => ['enabled' => true, 'server_name' => $node['server_name'], 'alpn' => ['h3'], ...($node['tls_insecure'] ? ['insecure' => true] : [])],
            ],
        }, $nodes);

        $names = array_column($outbounds, 'tag');
        $body = strtr($template, [
            '{{nodes}}' => $this->entries($outbounds, 4),
            '{{node_names}}' => $this->entries($names, 12),
        ]);

        return preg_match('/"(?:include|exclude|fallback)"\s*:/', $template)
            ? $this->applyGroupFilters($body, $nodes)
            : $body;
    }

    private function applyGroupFilters(string $body, array $nodes): string
    {
        $config = json_decode($body, flags: JSON_THROW_ON_ERROR);
        $tags = array_map(static fn ($outbound) => $outbound->tag ?? null, $config->outbounds);
        $changed = false;
        foreach ($config->outbounds as $group) {
            if (! in_array($group->type ?? null, ['selector', 'urltest'], true)
                || ! (property_exists($group, 'include') || property_exists($group, 'exclude') || property_exists($group, 'fallback'))) {
                continue;
            }

            $include = is_string($group->include ?? null) ? $group->include : '';
            $exclude = is_string($group->exclude ?? null) ? $group->exclude : '';
            $selected = $this->matchingNames($nodes, $include, $exclude);

            foreach ((array) ($group->fallback ?? []) as $fallback) {
                if ($selected !== []) {
                    break;
                }
                if (is_string($fallback) && $fallback !== '') {
                    $selected = in_array($fallback, $tags, true) ? [$fallback] : $this->matchingNames($nodes, $fallback);
                }
            }

            $static = is_array($group->outbounds ?? null) ? array_filter($group->outbounds, 'is_string') : [];
            $group->outbounds = array_values(array_unique([...$static, ...$selected]));
            unset($group->include, $group->exclude, $group->fallback);
            $changed = true;
        }

        return $changed ? json_encode($config, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n" : $body;
    }

    private function matchingNames(array $nodes, string $include, string $exclude = ''): array
    {
        $selected = array_filter($nodes, function (array $node) use ($include, $exclude): bool {
            $name = $node['original_name'] ?? $node['name'];

            return ($include === '' || $this->matches($include, $name))
                && ($exclude === '' || ! $this->matches($exclude, $name));
        });

        return array_column($selected, 'name');
    }

    private function matches(string $pattern, string $name): bool
    {
        return @preg_match('~(*LIMIT_MATCH=10000)(*LIMIT_DEPTH=100)(?:'.str_replace('~', '\\~', $pattern).')~iu', $name) === 1;
    }

    private function entries(array $values, int $indent): string
    {
        $json = json_encode($values, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return str_replace("\n", "\n".str_repeat(' ', $indent), trim(substr($json, 1, -1)));
    }
}
