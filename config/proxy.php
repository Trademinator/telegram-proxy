<?php

declare(strict_types=1);

return [
    'protocol_versions' => ['1'],
    'telegram' => [
        'enabled' => env('TELEGRAM_WEBHOOK_ENABLED', false),
        'token' => env('TELEGRAM_BOT_TOKEN'),
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        'paid_broadcasts' => false,
    ],
    'internal_listen' => env('PROXY_INTERNAL_LISTEN', 'unix:///run/trademinator-telegram-proxy/proxy.sock'),
    'telegram_sessions' => [
        'ttl' => (int) env('PROXY_TELEGRAM_SESSION_TTL', 2592000),
        'prefix' => env('PROXY_TELEGRAM_SESSION_PREFIX', 'trademinator_telegram_proxy:telegram:'),
        'locking' => true,
    ],
];
