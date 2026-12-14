<?php

namespace App\Services;

use App\Support\CountryCode;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\IpUtils;

class VpsNetworkLookup
{
    private const string RIPE = 'https://stat.ripe.net/data/';

    private const string GLOBALPING = 'https://api.globalping.io/v1/measurements';

    public function check(string $address, ?array $previous): array
    {
        $ip = $this->resolve($address);
        if ($ip === null) {
            return ['ip' => null, 'checked_at' => now()->timestamp];
        }

        $measurement = $this->startPing($ip);
        $resource = ['resource' => $ip];
        $asn = $this->get(self::RIPE.'network-info/data.json', $resource);
        $asns = $this->asns(data_get($asn, 'data.asns'));
        $prefix = $asn['data']['prefix'] ?? null;
        $identity = $asns !== [] && is_string($prefix) && IpUtils::checkIp($ip, $prefix)
            ? ['asns' => $asns, 'prefix' => $prefix] : null;

        $results = [
            'asn' => $identity,
            'profile' => $this->profile($ip),
            'tier1' => $identity === null ? null : $this->tier1(
                $this->get(self::RIPE.'looking-glass/data.json', $resource),
                $identity,
            ),
            'latency' => $measurement === null ? null : $this->pingResults($ip, $measurement),
        ];

        $at = now()->timestamp;
        $snapshot = ['ip' => $ip, 'checked_at' => $at];
        foreach ($results as $key => $data) {
            $old = ($previous['ip'] ?? null) === $ip ? ($previous[$key] ?? []) : [];
            $snapshot[$key] = [
                'ok' => $data !== null,
                'at' => $data === null ? ($old['at'] ?? null) : $at,
                'data' => $data ?? ($old['data'] ?? null),
            ];
        }

        return $snapshot;
    }

    public static function publicIp(mixed $ip): bool
    {
        return is_string($ip)
            && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false
            && ! IpUtils::checkIp($ip, ['224.0.0.0/4', 'ff00::/8', '::ffff:0:0/96']);
    }

    private function resolve(string $address): ?string
    {
        if (filter_var($address, FILTER_VALIDATE_IP) !== false) {
            return self::publicIp($address) ? inet_ntop(inet_pton($address)) : null;
        }

        $records = @dns_get_record($address, DNS_A | DNS_AAAA) ?: [];
        foreach (['ip', 'ipv6'] as $key) {
            $ips = array_values(array_filter(array_column($records, $key), self::publicIp(...)));
            if ($ips !== []) {
                sort($ips, SORT_STRING);

                return inet_ntop(inet_pton($ips[0]));
            }
        }

        return null;
    }

    private function profile(string $ip): ?array
    {
        $data = $this->get('https://api.ipquery.io/'.rawurlencode($ip), ['format' => 'json']);
        $found = $data['ip'] ?? null;
        if (! self::publicIp($found) || inet_pton($found) !== inet_pton($ip)) {
            return null;
        }

        $risk = $data['risk'] ?? [];
        $score = $risk['risk_score'] ?? null;
        $country = $data['location']['country_code'] ?? null;

        return [
            'country_code' => is_string($country) && in_array(strtoupper($country), CountryCode::ALL, true) ? strtoupper($country) : null,
            'organization' => $this->label($data['isp']['org'] ?? null),
            'score' => is_int($score) && $score >= 0 && $score <= 100 ? $score : null,
            'level' => $this->label($risk['assessment']['level'] ?? null),
            'coverage' => $this->label($risk['assessment']['coverage'] ?? null),
            'flags' => array_keys(array_filter(
                ['机房' => 'is_datacenter', 'VPN' => 'is_vpn', '代理' => 'is_proxy', 'Tor' => 'is_tor'],
                fn (string $key) => ($risk[$key] ?? null) === true,
            )),
        ];
    }

    private function tier1(?array $response, array $identity): ?array
    {
        $networks = [];
        $observed = false;
        $catalog = config('vps-network.tier1');
        foreach ((array) data_get($response, 'data.rrcs', []) as $collector) {
            foreach ((array) ($collector['peers'] ?? []) as $peer) {
                $path = $peer['as_path'] ?? null;
                if (($peer['prefix'] ?? null) !== $identity['prefix'] || ! is_string($path)
                    || ! preg_match('/^\d{1,10}(?: +\d{1,10}){0,63}$/D', $path)) {
                    continue;
                }
                $path = $this->asns(preg_split('/ +/', $path));
                $origin = array_pop($path);
                if (! in_array($origin, $identity['asns'], true)) {
                    continue;
                }
                $observed = true;
                $neighbor = end($path);
                foreach (array_intersect($path, array_keys($catalog)) as $asn) {
                    $adjacent = $asn === $neighbor;
                    if (! isset($networks[$asn]) || ($adjacent && ! $networks[$asn]['adjacent'])) {
                        $networks[$asn] = ['asn' => $asn, 'adjacent' => $adjacent, 'path' => [...$path, $origin]];
                    }
                }
            }
        }

        usort($networks, fn (array $a, array $b) => ($b['adjacent'] <=> $a['adjacent']) ?: ($a['asn'] <=> $b['asn']));

        return $observed ? $networks : null;
    }

    private function startPing(string $ip): ?string
    {
        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5)
                ->post(self::GLOBALPING, [
                    'type' => 'ping', 'target' => $ip, 'measurementOptions' => ['packets' => 3],
                    'locations' => collect(config('vps-network.points'))->map(fn (array $point, string $country) => array_filter([
                        'country' => $country, 'city' => $point['city'] ?? null, 'limit' => 1,
                    ]))->values()->all(),
                ]);
        } catch (ConnectionException) {
            return null;
        }

        $id = $response->successful() ? $response->json('id') : null;

        return is_string($id) && preg_match('/^[a-zA-Z0-9]{1,64}$/D', $id) ? $id : null;
    }

    private function pingResults(string $ip, string $id): ?array
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            if ($attempt > 0) {
                sleep(1);
            }
            $data = $this->get(self::GLOBALPING.'/'.$id);
            if (($data['status'] ?? null) === 'in-progress') {
                continue;
            }
            if (($data['status'] ?? null) !== 'finished' || ($data['target'] ?? null) !== $ip) {
                return null;
            }

            $points = [];
            foreach ((array) ($data['results'] ?? []) as $row) {
                $probe = $row['probe'] ?? [];
                $country = $probe['country'] ?? null;
                $city = $probe['city'] ?? null;
                $point = is_string($country) ? config('vps-network.points')[$country] ?? null : null;
                if ($point === null || isset($points[$country]) || (isset($point['city']) && $city !== $point['city'])) {
                    continue;
                }
                $stats = $row['result']['stats'] ?? [];
                $resolved = $row['result']['resolvedAddress'] ?? null;
                $finished = ($row['result']['status'] ?? null) === 'finished'
                    && self::publicIp($resolved) && inet_pton($resolved) === inet_pton($ip);
                $rtt = $stats['avg'] ?? null;
                $loss = $stats['loss'] ?? null;
                $received = $stats['rcv'] ?? null;
                $points[$country] = [
                    'city' => $this->label($city),
                    'network' => $this->label($probe['network'] ?? null),
                    'asn' => $this->asns([$probe['asn'] ?? null])[0] ?? null,
                    'rtt_ms' => $finished && is_int($received) && $received > 0 && $this->inRange($rtt, 60000) ? $rtt : null,
                    'loss' => $finished && $this->inRange($loss, 100) ? $loss : null,
                ];
            }

            return ['id' => $id, 'points' => $points];
        }

        return null;
    }

    private function get(string $url, array $query = []): ?array
    {
        try {
            $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(2)->timeout(5)->get($url, $query);
        } catch (ConnectionException) {
            return null;
        }

        $data = $response->successful() ? $response->json() : null;

        return is_array($data) ? $data : null;
    }

    private function asns(mixed $values): array
    {
        return array_values(array_unique(array_map(intval(...), array_filter((array) $values, fn (mixed $value) =>
            (is_int($value) || is_string($value)) && ctype_digit((string) $value) && $value > 0 && $value < 4294967295))));
    }

    private function label(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? Str::limit(trim($value), 120) : null;
    }

    private function inRange(mixed $value, int $max): bool
    {
        return (is_int($value) || is_float($value)) && $value >= 0 && $value <= $max;
    }
}
