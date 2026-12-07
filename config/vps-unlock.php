<?php

return [
    'protocol' => 'nanmonee-unlock-v1',
    'auto_interval_seconds' => 21600,
    'manual_cooldown_seconds' => 300,
    'stale_after_seconds' => 43200,
    'timeout_ms' => 8000,
    'statuses' => ['unlocked', 'restricted', 'blocked', 'error'],
    'groups' => [
        'base' => '基础与位置',
        'social' => '社交平台',
        'ai' => 'AI 服务',
        'streaming' => '流媒体',
    ],
    'services' => [
        'google' => ['label' => 'Google', 'short_label' => 'Google', 'group' => 'base'],
        'youtube' => ['label' => 'YouTube', 'short_label' => 'YouTube', 'group' => 'base'],
        'facebook' => ['label' => 'Facebook', 'short_label' => 'Facebook', 'group' => 'social'],
        'x' => ['label' => 'X (Twitter)', 'short_label' => 'X', 'group' => 'social'],
        'instagram' => ['label' => 'Instagram', 'short_label' => 'Instagram', 'group' => 'social'],
        'tiktok' => ['label' => 'TikTok', 'short_label' => 'TikTok', 'group' => 'social'],
        'reddit' => ['label' => 'Reddit', 'short_label' => 'Reddit', 'group' => 'social'],
        'openai' => ['label' => 'OpenAI / ChatGPT', 'short_label' => 'OpenAI', 'group' => 'ai'],
        'claude' => ['label' => 'Claude Code', 'short_label' => 'Claude Code', 'group' => 'ai'],
        'gemini' => ['label' => 'Google Gemini', 'short_label' => 'Gemini', 'group' => 'ai'],
        'netflix' => ['label' => 'Netflix', 'short_label' => 'Netflix', 'group' => 'streaming'],
        'disney_plus' => ['label' => 'Disney+', 'short_label' => 'Disney+', 'group' => 'streaming'],
        'prime_video' => ['label' => 'Amazon Prime Video', 'short_label' => 'Prime Video', 'group' => 'streaming'],
        'spotify' => ['label' => 'Spotify', 'short_label' => 'Spotify', 'group' => 'streaming'],
    ],
    // Strictly limited subset displayed on the member-facing subscription page.
    'member_services' => ['google', 'facebook', 'tiktok', 'openai', 'gemini'],
];
