<?php

return [
    'storage_path' => env('MIHOMO_RULES_STORAGE_PATH', storage_path('app/mihomo-rules')),
    'min_bytes' => 1024,
    'max_bytes' => 4 * 1024 * 1024,
    'sets' => [
        'cn-domain' => env('MIHOMO_RULES_CN_DOMAIN_URL', 'https://raw.githubusercontent.com/MetaCubeX/meta-rules-dat/meta/geo/geosite/cn.mrs'),
        'cn-ip' => env('MIHOMO_RULES_CN_IP_URL', 'https://raw.githubusercontent.com/MetaCubeX/meta-rules-dat/meta/geo/geoip/cn.mrs'),
    ],
];
