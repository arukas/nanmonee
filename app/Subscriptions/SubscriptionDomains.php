<?php

namespace App\Subscriptions;

use App\Models\SiteResetSetting;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class SubscriptionDomains
{
    public static function primary(): string
    {
        $url = parse_url(config('app.url'));
        $port = $url['port'] ?? 443;

        return strtolower($url['host']).($port === 443 ? '' : ':'.$port);
    }

    /** @return list<string> */
    public static function parse(?string $input): array
    {
        $domains = [];
        foreach (preg_split('/\r\n?|\n/', $input ?? '') as $line => $value) {
            $domain = strtolower(trim($value));
            if ($domain === '') {
                continue;
            }
            $domain = preg_replace('~\Ahttps://|/\z~', '', $domain);
            if (! preg_match('/\.[a-z][a-z0-9-]*\z/', $domain)
                || ! filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
                throw ValidationException::withMessages(['domains' => '第 '.($line + 1).' 行请填写完整域名，不带端口、路径或查询参数。']);
            }
            if ($domain === self::primary() || in_array($domain, $domains, true)) {
                throw ValidationException::withMessages(['domains' => '第 '.($line + 1).' 行与主站或已有域名重复。']);
            }
            $domains[] = $domain;
        }

        return $domains;
    }

    /** @return list<string> */
    public static function choices(SiteResetSetting $settings): array
    {
        $alternates = $settings->subscription_domains ?? [];
        $primary = self::primary();

        return array_values(array_unique($settings->prefer_subscription_domain
            ? [...$alternates, $primary] : [$primary, ...$alternates]));
    }

    public static function originFor(Request $request): string
    {
        $fallback = rtrim((string) config('app.url'), '/');
        if (! $request->isSecure()) {
            return $fallback;
        }

        $host = strtolower($request->getHttpHost());
        $allowed = [self::primary(), ...(SiteResetSetting::find(1)?->subscription_domains ?? [])];

        return in_array($host, $allowed, true) ? 'https://'.$host : $fallback;
    }
}
