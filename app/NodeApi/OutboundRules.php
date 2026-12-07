<?php

namespace App\NodeApi;

use App\Models\OutboundRuleSet;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use stdClass;

class OutboundRules
{
    public const string PROTOCOL = 'nanmonee-egress-v1';

    public const string EXTENDED_PROTOCOL = 'nanmonee-egress-v2';

    public const string WARP_PROTOCOL = 'nanmonee-warp-v1';

    public const string PROTOCOL_EGRESS = 'nanmonee-egress-protocol-v1';

    public const string RULE_SET_PROTOCOL = 'nanmonee-rule-set-v1';

    public const int MAX_LENGTH = 32768;

    private const array ALLOWED_FIELDS = [
        'action', 'outbound', 'network', 'port', 'protocol',
        'domain', 'domain_suffix', 'domain_keyword', 'domain_regex', 'ip_cidr', 'rule_set',
    ];

    private const array MATCH_FIELDS = [
        'network', 'port', 'protocol', 'domain', 'domain_suffix', 'domain_keyword', 'domain_regex', 'ip_cidr', 'rule_set',
    ];

    private const array ALLOWED_PROTOCOLS = [
        'bittorrent',
    ];

    private const array DOMAIN_FIELDS = [
        'domain', 'domain_suffix', 'domain_keyword', 'domain_regex',
    ];

    public static function parse(?string $value, bool $allowRoute = false): array
    {
        if ($value === null || trim($value) === '') {
            return [];
        }

        $rules = json_decode($value, false, 8);
        if (! is_array($rules) || count($rules) > 64) {
            throw ValidationException::withMessages(['outbound_rules' => '请输入最多 64 条出站规则的 JSON 数组。']);
        }

        $parsed = [];
        foreach ($rules as $index => $rule) {
            $number = $index + 1;
            if (! $rule instanceof stdClass) {
                throw ValidationException::withMessages(['outbound_rules' => "第 {$number} 条规则须为 JSON 对象。"]);
            }
            $keys = array_keys((array) $rule);
            if (array_diff($keys, self::ALLOWED_FIELDS) !== []) {
                throw ValidationException::withMessages(['outbound_rules' => "第 {$number} 条包含不支持的字段。"]);
            }

            $action = property_exists($rule, 'action') ? $rule->action : (property_exists($rule, 'outbound') ? 'route' : null);
            if (! in_array($action, ['reject', 'route'], true)) {
                throw ValidationException::withMessages([
                    'outbound_rules' => $allowRoute
                        ? "第 {$number} 条须指定 action 为 reject 或 route（或直接填写 outbound: warp / direct）。"
                        : "第 {$number} 条须使用 reject，并填写目标匹配条件。",
                ]);
            }
            if ($action === 'route' && ! $allowRoute) {
                throw ValidationException::withMessages(['outbound_rules' => "第 {$number} 条全局出站规则仅支持 reject，不支持 route / outbound。"]);
            }

            $entry = ['action' => $action];
            if ($action === 'reject') {
                if (property_exists($rule, 'outbound')) {
                    throw ValidationException::withMessages(['outbound_rules' => "第 {$number} 条为 reject 规则，不能同时填写 outbound。"]);
                }
            } else {
                $outbound = $rule->outbound ?? null;
                if (! is_string($outbound) || ! in_array($outbound, ['warp', 'direct'], true)) {
                    throw ValidationException::withMessages(['outbound_rules' => "第 {$number} 条 route 规则须指定 outbound 为 warp 或 direct。"]);
                }
                $entry['outbound'] = $outbound;
            }

            $hasDomain = array_any(self::DOMAIN_FIELDS, fn (string $field): bool => property_exists($rule, $field));
            $hasIpCidr = property_exists($rule, 'ip_cidr');
            if ($hasIpCidr && $hasDomain) {
                throw ValidationException::withMessages(['outbound_rules' => "第 {$number} 条不能在同一条规则中同时填写 ip_cidr 与域名匹配字段。"]);
            }

            $matchedCount = 0;
            foreach (self::MATCH_FIELDS as $field) {
                if (! property_exists($rule, $field)) {
                    continue;
                }
                $matchedCount++;
                $values = Arr::wrap($rule->$field);
                $maxValues = $field === 'domain_regex' ? 32 : 64;
                if ($values === [] || count($values) > $maxValues || ! array_all($values, fn ($item): bool => self::validValue($field, $item))) {
                    throw ValidationException::withMessages(['outbound_rules' => "第 {$number} 条的 {$field} 无效。请核对取值类型、格式与数量限制。"]);
                }
                $normalized = match ($field) {
                    'port' => $values,
                    'domain_regex', 'domain_keyword' => $values,
                    default => array_map(strtolower(...), $values),
                };
                $entry[$field] = array_values(array_unique($normalized));
            }
            if ($matchedCount === 0) {
                throw ValidationException::withMessages(['outbound_rules' => "第 {$number} 条须至少填写一个匹配条件（如 protocol、domain_suffix、domain_regex、port、ip_cidr 或 network）。"]);
            }
            $parsed[] = $entry;
        }

        if (strlen(json_encode($parsed, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) > self::MAX_LENGTH) {
            throw ValidationException::withMessages(['outbound_rules' => '格式化后的出站规则须在 32,768 字符以内。']);
        }

        return $parsed;
    }

    public static function ruleSetTags(array $rules): array
    {
        return array_values(array_unique(array_merge([], ...array_column($rules, 'rule_set'))));
    }

    public static function requiresExtendedAgent(array $rules): bool
    {
        return array_any($rules, fn (array $rule): bool => isset($rule['ip_cidr']));
    }

    public static function requiresWarpAgent(array $rules): bool
    {
        return array_any($rules, function (array $rule): bool {
            if (($rule['action'] ?? 'reject') !== 'reject' || isset($rule['outbound'])) {
                return true;
            }
            if (isset($rule['network']) || isset($rule['domain_keyword']) || isset($rule['domain_regex'])) {
                return true;
            }
            if (isset($rule['ip_cidr']) && count($rule) > 2) {
                return true;
            }

            return false;
        });
    }

    public static function requiresProtocolAgent(array $rules): bool
    {
        return array_any($rules, fn (array $rule): bool => isset($rule['protocol']));
    }

    public static function usesWarpOutbound(array $rules): bool
    {
        return array_any($rules, fn (array $rule): bool => ($rule['outbound'] ?? null) === 'warp');
    }

    private static function validValue(string $field, mixed $item): bool
    {
        if ($field === 'rule_set') {
            return is_string($item) && preg_match(OutboundRuleSet::TAG_PATTERN, $item) === 1;
        }
        if ($field === 'port') {
            return is_int($item) && $item >= 1 && $item <= 65535;
        }
        if ($field === 'network') {
            return is_string($item) && in_array(strtolower($item), ['tcp', 'udp'], true);
        }
        if ($field === 'protocol') {
            return is_string($item) && in_array(strtolower($item), self::ALLOWED_PROTOCOLS, true);
        }
        if ($field === 'domain_keyword') {
            return is_string($item) && $item !== '' && strlen($item) <= 128 && preg_match('/[\x00-\x1f\x7f]/', $item) !== 1;
        }
        if ($field === 'domain_regex') {
            if (! is_string($item) || $item === '' || strlen($item) > 256 || preg_match('/[\x00-\x1f\x7f]/', $item) === 1) {
                return false;
            }
            // Reject PCRE-only lookarounds and backreferences that Go's RE2 does not support.
            if (preg_match('/\(\?[=!<]|\\\\[1-9]/', $item) === 1) {
                return false;
            }

            return @preg_match('/'.str_replace('/', '\/', $item).'/', '') !== false;
        }
        if ($field === 'ip_cidr') {
            if (! is_string($item) || ! preg_match('/\A([^\/]+)\/(0|[1-9][0-9]{0,2})\z/', $item, $matches)) {
                return false;
            }

            return match (true) {
                filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false => (int) $matches[2] <= 32,
                filter_var($matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false => (int) $matches[2] <= 128,
                default => false,
            };
        }

        return is_string($item) && strlen($item) <= 253
            && preg_match('/\A(?![0-9.]+\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/i', $item) === 1;
    }
}
