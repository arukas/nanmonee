<?php

return [
    // This shortlist is used to label observations, not to infer contracts.
    'tier1' => [
        174 => 'Cogent', 701 => 'Verizon', 1299 => 'Arelion', 2914 => 'NTT',
        3257 => 'GTT', 3320 => 'Deutsche Telekom', 3356 => 'Lumen',
        3491 => 'PCCW Global', 5511 => 'Orange', 6453 => 'Tata Communications',
        6461 => 'Zayo', 6762 => 'Sparkle', 7018 => 'AT&T',
    ],
    'points' => [
        'JP' => ['label' => '东京', 'city' => 'Tokyo'],
        'HK' => ['label' => '香港'],
        'SG' => ['label' => '新加坡'],
        'US' => ['label' => '洛杉矶', 'city' => 'Los Angeles'],
        'DE' => ['label' => '法兰克福', 'city' => 'Frankfurt'],
        'AU' => ['label' => '悉尼', 'city' => 'Sydney'],
    ],
    'carriers' => [
        'ct' => [
            'label' => '中国电信 · 北京', 'ip' => '219.141.136.12',
            'lines' => [4134 => '163 骨干', 4809 => 'CN2', 23764 => '电信国际'],
        ],
        'cu' => [
            'label' => '中国联通 · 北京', 'ip' => '202.106.0.20',
            'lines' => [4837 => '169 骨干', 9929 => '联通精品网', 10099 => '联通国际'],
        ],
        'cm' => [
            'label' => '中国移动 · 上海', 'ip' => '211.136.112.50',
            'lines' => [9808 => 'CMNET', 58453 => 'CMI', 58807 => 'CMIN2'],
        ],
    ],
];
