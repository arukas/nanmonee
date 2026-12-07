<?php

/*
|--------------------------------------------------------------------------
| Telegram Bot
|--------------------------------------------------------------------------
|
| The token and numeric chat ID are read here so business code never calls
| env() directly. TELEGRAM_SERVICE_ENABLE is a strict environment switch:
| anything other than a literal truthy boolean is treated as disabled.
|
*/

$serviceEnabled = filter_var(
    env('TELEGRAM_SERVICE_ENABLE', false),
    FILTER_VALIDATE_BOOL,
    FILTER_NULL_ON_FAILURE
);

$groupValue = env('TELEGRAM_GROUP_ID');
$groupId = is_string($groupValue) && trim($groupValue) !== ''
    ? filter_var(trim($groupValue), FILTER_VALIDATE_INT)
    : false;

return [
    'enabled' => $serviceEnabled === true,

    'bot_token' => is_string(env('TELEGRAM_BOT_TOKEN')) && trim(env('TELEGRAM_BOT_TOKEN')) !== ''
        ? trim(env('TELEGRAM_BOT_TOKEN'))
        : null,

    'group_id' => $groupId !== false && $groupId !== 0 ? $groupId : null,

    'api_base' => 'https://api.telegram.org',

    'webhook_path' => 'api/telegram/webhook',
    'webhook_base_url' => env('TELEGRAM_WEBHOOK_BASE_URL'),

    'queue' => 'telegram',

    'http_timeout' => 10,

    'http_connect_timeout' => 5,

    'retry_after_fallback' => 5,

    'max_attempts' => 6,

    'max_webhook_bytes' => 65536,
];
