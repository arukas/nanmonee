<?php

namespace App\NodeApi;

use Illuminate\Validation\ValidationException;

class WarpConfig
{
    public const int MAX_PROFILE_LENGTH = 16384;

    public const int DEFAULT_MTU = 1280;

    public const int DEFAULT_WORKERS = 1;

    public const int DEFAULT_KEEPALIVE = 25;

    private const string HOSTNAME = '/\A(?![0-9.]+\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i';

    /**
     * Parse a wgcf-profile.conf (WireGuard INI) document and apply form overrides.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function fromProfile(string $profile, array $overrides = []): array
    {
        $section = '';
        $interface = [];
        $peer = [];

        foreach (preg_split('/\r\n|\r|\n/', $profile) ?: [] as $rawLine) {
            $line = trim((string) preg_replace('/[;#].*\z/', '', $rawLine));
            if ($line === '') {
                continue;
            }
            if (preg_match('/\A\[([^\]]+)\]\z/', $line, $matches) === 1) {
                $section = strtolower(trim($matches[1]));

                continue;
            }
            $position = strpos($line, '=');
            if ($position === false) {
                throw ValidationException::withMessages(['warp_profile' => 'wgcf-profile.conf 格式无效：存在无法解析的配置行。']);
            }
            $key = strtolower(trim(substr($line, 0, $position)));
            $value = trim(substr($line, $position + 1));
            if ($section === 'interface') {
                $interface[$key] = $value;
            } elseif ($section === 'peer') {
                $peer[$key] = $value;
            }
        }

        if (! isset($interface['privatekey'], $interface['address'], $peer['publickey'], $peer['endpoint'])) {
            throw ValidationException::withMessages([
                'warp_profile' => 'wgcf-profile.conf 缺少必填字段（[Interface] 的 PrivateKey/Address 或 [Peer] 的 PublicKey/Endpoint）。',
            ]);
        }

        [$endpointAddress, $endpointPort] = self::parseEndpoint($peer['endpoint']);
        $addresses = self::splitList($interface['address']);
        $allowedIps = isset($peer['allowedips']) && trim($peer['allowedips']) !== ''
            ? self::splitList($peer['allowedips'])
            : ['0.0.0.0/0', '::/0'];

        $profileMtu = isset($interface['mtu']) && ctype_digit($interface['mtu']) ? (int) $interface['mtu'] : null;
        $profileKeepalive = isset($peer['persistentkeepalive']) && ctype_digit($peer['persistentkeepalive'])
            ? (int) $peer['persistentkeepalive']
            : null;

        $mtu = array_key_exists('mtu', $overrides) && $overrides['mtu'] !== null && $overrides['mtu'] !== ''
            ? (int) $overrides['mtu']
            : ($profileMtu ?? self::DEFAULT_MTU);

        $workers = array_key_exists('workers', $overrides) && $overrides['workers'] !== null && $overrides['workers'] !== ''
            ? (int) $overrides['workers']
            : self::DEFAULT_WORKERS;

        $keepalive = array_key_exists('persistent_keepalive', $overrides) && $overrides['persistent_keepalive'] !== null && $overrides['persistent_keepalive'] !== ''
            ? (int) $overrides['persistent_keepalive']
            : ($profileKeepalive ?? self::DEFAULT_KEEPALIVE);

        $ipv6Enabled = (bool) ($overrides['ipv6_enabled'] ?? false);
        $reserved = self::parseReserved($overrides['reserved'] ?? null);

        return self::validate([
            'private_key' => $interface['privatekey'],
            'address' => $addresses,
            'peer_public_key' => $peer['publickey'],
            'endpoint_address' => $endpointAddress,
            'endpoint_port' => $endpointPort,
            'allowed_ips' => $allowedIps,
            'mtu' => $mtu,
            'workers' => $workers,
            'persistent_keepalive' => $keepalive,
            'reserved' => $reserved,
            'ipv6_enabled' => $ipv6Enabled,
        ]);
    }

    /**
     * Update non-credential tuning options on an already stored WARP configuration.
     *
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function updateOptions(array $existing, array $overrides): array
    {
        $updated = $existing;
        if (array_key_exists('mtu', $overrides) && $overrides['mtu'] !== null && $overrides['mtu'] !== '') {
            $updated['mtu'] = (int) $overrides['mtu'];
        }
        if (array_key_exists('workers', $overrides) && $overrides['workers'] !== null && $overrides['workers'] !== '') {
            $updated['workers'] = (int) $overrides['workers'];
        }
        if (array_key_exists('persistent_keepalive', $overrides) && $overrides['persistent_keepalive'] !== null && $overrides['persistent_keepalive'] !== '') {
            $updated['persistent_keepalive'] = (int) $overrides['persistent_keepalive'];
        }
        if (array_key_exists('ipv6_enabled', $overrides)) {
            $updated['ipv6_enabled'] = (bool) $overrides['ipv6_enabled'];
        }
        if (array_key_exists('reserved', $overrides) && is_string($overrides['reserved']) && trim($overrides['reserved']) !== '') {
            $trimmed = strtolower(trim($overrides['reserved']));
            $updated['reserved'] = in_array($trimmed, ['[]', 'none', 'clear'], true)
                ? null
                : self::parseReserved($overrides['reserved']);
        }

        return self::validate($updated);
    }

    /**
     * Validate and normalize a WARP configuration structure.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function validate(array $config): array
    {
        $privateKey = is_string($config['private_key'] ?? null) ? trim($config['private_key']) : '';
        if (! self::validWireGuardKey($privateKey)) {
            throw ValidationException::withMessages(['warp_profile' => 'WARP PrivateKey 须为有效的 32 字节 Base64 WireGuard 密钥。']);
        }

        $peerPublicKey = is_string($config['peer_public_key'] ?? null) ? trim($config['peer_public_key']) : '';
        if (! self::validWireGuardKey($peerPublicKey)) {
            throw ValidationException::withMessages(['warp_profile' => 'WARP PublicKey 须为有效的 32 字节 Base64 WireGuard 公钥。']);
        }

        $addresses = self::normalizeCidrs($config['address'] ?? [], 'warp_profile', 'WARP Address 须包含 1–2 个有效的 IPv4/IPv6 CIDR 地址。', 2);
        $hasIpv4 = array_any($addresses, fn (string $cidr): bool => self::cidrFamily($cidr) === 4);
        $ipv6Enabled = (bool) ($config['ipv6_enabled'] ?? false);
        if (! $ipv6Enabled && ! $hasIpv4) {
            throw ValidationException::withMessages(['warp_profile' => '未启用 IPv6 时，WARP Address 须至少包含一个 IPv4 地址。']);
        }

        $allowedIps = self::normalizeCidrs($config['allowed_ips'] ?? ['0.0.0.0/0', '::/0'], 'warp_profile', 'WARP AllowedIPs 须为有效的 CIDR 列表。', 16);

        $endpointAddress = is_string($config['endpoint_address'] ?? null) ? strtolower(trim($config['endpoint_address'])) : '';
        if (! self::validEndpointAddress($endpointAddress)) {
            throw ValidationException::withMessages(['warp_profile' => 'WARP Endpoint 地址须为有效域名或 IPv4/IPv6 地址。']);
        }
        if (filter_var($endpointAddress, FILTER_VALIDATE_IP) !== false) {
            $endpointAddress = (string) inet_ntop((string) inet_pton($endpointAddress));
        }

        $endpointPort = is_int($config['endpoint_port'] ?? null) ? $config['endpoint_port'] : 0;
        if ($endpointPort < 1 || $endpointPort > 65535) {
            throw ValidationException::withMessages(['warp_profile' => 'WARP Endpoint 端口须为 1–65535 的整数。']);
        }

        $mtu = is_int($config['mtu'] ?? null) ? $config['mtu'] : self::DEFAULT_MTU;
        if ($mtu < 576 || $mtu > 1500) {
            throw ValidationException::withMessages(['warp_mtu' => 'WARP MTU 须为 576–1500 的整数（默认 1280）。']);
        }

        $workers = is_int($config['workers'] ?? null) ? $config['workers'] : self::DEFAULT_WORKERS;
        if ($workers < 1 || $workers > 16) {
            throw ValidationException::withMessages(['warp_workers' => 'WARP Workers 须为 1–16 的整数（默认 1）。']);
        }

        $keepalive = is_int($config['persistent_keepalive'] ?? null) ? $config['persistent_keepalive'] : self::DEFAULT_KEEPALIVE;
        if ($keepalive < 0 || $keepalive > 65535) {
            throw ValidationException::withMessages(['warp_persistent_keepalive' => 'WARP PersistentKeepalive 须为 0–65535 的整数（0 表示关闭，默认 25）。']);
        }

        $reserved = $config['reserved'] ?? null;
        if ($reserved !== null) {
            if (! is_array($reserved) || count($reserved) !== 3 || ! array_all($reserved, fn ($b): bool => is_int($b) && $b >= 0 && $b <= 255)) {
                throw ValidationException::withMessages(['warp_reserved' => 'WARP Reserved 须为 3 个 0–255 的整数，或 3 字节 Base64（wgcf client_id）。']);
            }
            $reserved = array_values($reserved);
        }

        $normalized = [
            'private_key' => $privateKey,
            'address' => $addresses,
            'peer_public_key' => $peerPublicKey,
            'endpoint_address' => $endpointAddress,
            'endpoint_port' => $endpointPort,
            'allowed_ips' => $allowedIps,
            'mtu' => $mtu,
            'workers' => $workers,
            'persistent_keepalive' => $keepalive,
            'ipv6_enabled' => $ipv6Enabled,
        ];
        if ($reserved !== null) {
            $normalized['reserved'] = $reserved;
        }

        return $normalized;
    }

    /**
     * Non-secret summary for UI rendering and audit snapshots.
     *
     * @param  array<string, mixed>|null  $config
     * @return array<string, mixed>|null
     */
    public static function summary(?array $config): ?array
    {
        if ($config === null) {
            return null;
        }
        $host = (string) ($config['endpoint_address'] ?? '');
        $port = (int) ($config['endpoint_port'] ?? 2408);
        $endpoint = str_contains($host, ':') ? "[{$host}]:{$port}" : "{$host}:{$port}";

        return [
            'endpoint' => $endpoint,
            'addresses' => array_values((array) ($config['address'] ?? [])),
            'mtu' => (int) ($config['mtu'] ?? self::DEFAULT_MTU),
            'workers' => (int) ($config['workers'] ?? self::DEFAULT_WORKERS),
            'persistent_keepalive' => (int) ($config['persistent_keepalive'] ?? self::DEFAULT_KEEPALIVE),
            'ipv6_enabled' => (bool) ($config['ipv6_enabled'] ?? false),
            'has_reserved' => isset($config['reserved']) && is_array($config['reserved']) && count($config['reserved']) === 3,
        ];
    }

    /**
     * Wire payload for /api/node/v1/config.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    public static function toAgentPayload(array $config): array
    {
        $payload = [
            'private_key' => $config['private_key'],
            'address' => array_values($config['address']),
            'peer_public_key' => $config['peer_public_key'],
            'endpoint_address' => $config['endpoint_address'],
            'endpoint_port' => (int) $config['endpoint_port'],
            'allowed_ips' => array_values($config['allowed_ips'] ?? ['0.0.0.0/0', '::/0']),
            'mtu' => (int) ($config['mtu'] ?? self::DEFAULT_MTU),
            'workers' => (int) ($config['workers'] ?? self::DEFAULT_WORKERS),
            'persistent_keepalive' => (int) ($config['persistent_keepalive'] ?? self::DEFAULT_KEEPALIVE),
            'ipv6_enabled' => (bool) ($config['ipv6_enabled'] ?? false),
        ];
        if (isset($config['reserved']) && is_array($config['reserved']) && count($config['reserved']) === 3) {
            $payload['reserved'] = array_values(array_map(intval(...), $config['reserved']));
        }

        return $payload;
    }

    /** @return array{0: string, 1: int} */
    private static function parseEndpoint(string $raw): array
    {
        $endpoint = trim($raw);
        if (preg_match('/\A\[([^\]]+)\]:([0-9]{1,5})\z/', $endpoint, $matches) === 1) {
            return [$matches[1], (int) $matches[2]];
        }
        $colon = strrpos($endpoint, ':');
        if ($colon === false || str_contains(substr($endpoint, 0, $colon), ':')) {
            throw ValidationException::withMessages(['warp_profile' => 'WARP Endpoint 格式须为 主机:端口 或 [IPv6]:端口，例如 engage.cloudflareclient.com:2408。']);
        }
        $port = substr($endpoint, $colon + 1);
        if (! ctype_digit($port)) {
            throw ValidationException::withMessages(['warp_profile' => 'WARP Endpoint 端口须为 1–65535 的整数。']);
        }

        return [substr($endpoint, 0, $colon), (int) $port];
    }

    /** @return list<string> */
    private static function splitList(string $raw): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $raw)), fn (string $v): bool => $v !== ''));
    }

    /** @return list<int>|null */
    private static function parseReserved(mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }
        if (is_array($raw)) {
            return array_values($raw);
        }
        if (! is_string($raw)) {
            throw ValidationException::withMessages(['warp_reserved' => 'WARP Reserved 格式无效。']);
        }
        $trimmed = trim($raw);
        if ($trimmed === '' || in_array(strtolower($trimmed), ['[]', 'none', 'clear'], true)) {
            return null;
        }
        if (str_starts_with($trimmed, '[')) {
            $decoded = json_decode($trimmed, true);
            if (! is_array($decoded) || count($decoded) !== 3 || ! array_all($decoded, fn ($b): bool => is_int($b) && $b >= 0 && $b <= 255)) {
                throw ValidationException::withMessages(['warp_reserved' => 'WARP Reserved JSON 数组须包含 3 个 0–255 的整数，例如 [1, 2, 3]。']);
            }

            return array_values($decoded);
        }
        if (str_contains($trimmed, ',')) {
            $parts = array_map(trim(...), explode(',', $trimmed));
            if (count($parts) !== 3 || ! array_all($parts, fn (string $p): bool => ctype_digit($p) && (int) $p <= 255)) {
                throw ValidationException::withMessages(['warp_reserved' => 'WARP Reserved 逗号格式须为 3 个 0–255 的整数，例如 1,2,3。']);
            }

            return array_values(array_map(intval(...), $parts));
        }
        $bytes = base64_decode($trimmed, true);
        if ($bytes !== false && strlen($bytes) === 3) {
            return array_values(unpack('C3', $bytes));
        }

        throw ValidationException::withMessages(['warp_reserved' => 'WARP Reserved 须为 3 个 0–255 的整数（如 1,2,3 或 [1,2,3]）或 3 字节 Base64 client_id。']);
    }

    private static function validWireGuardKey(string $key): bool
    {
        if ($key === '' || strlen($key) > 64) {
            return false;
        }
        $decoded = base64_decode($key, true);

        return $decoded !== false && strlen($decoded) === 32;
    }

    /**
     * @param  mixed  $items
     * @return list<string>
     */
    private static function normalizeCidrs(mixed $items, string $field, string $message, int $max): array
    {
        if (! is_array($items) || $items === [] || count($items) > $max) {
            throw ValidationException::withMessages([$field => $message]);
        }
        $normalized = [];
        foreach ($items as $item) {
            if (! is_string($item) || ! preg_match('/\A([^\/]+)\/(0|[1-9][0-9]{0,2})\z/', trim($item), $matches)) {
                throw ValidationException::withMessages([$field => $message]);
            }
            $ip = $matches[1];
            $prefix = (int) $matches[2];
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && $prefix <= 32) {
                $normalized[] = inet_ntop((string) inet_pton($ip)).'/'.$prefix;
            } elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false && $prefix <= 128) {
                $normalized[] = inet_ntop((string) inet_pton($ip)).'/'.$prefix;
            } else {
                throw ValidationException::withMessages([$field => $message]);
            }
        }

        return array_values(array_unique($normalized));
    }

    private static function cidrFamily(string $cidr): int
    {
        $ip = explode('/', $cidr, 2)[0];

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? 4 : 6;
    }

    private static function validEndpointAddress(string $address): bool
    {
        if ($address === '' || strlen($address) > 253) {
            return false;
        }
        if (filter_var($address, FILTER_VALIDATE_IP) !== false) {
            return true;
        }

        return preg_match(self::HOSTNAME, $address) === 1;
    }
}
