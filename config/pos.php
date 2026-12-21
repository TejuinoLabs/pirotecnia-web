<?php

return [
    'timezone' => 'America/Mexico_City',
    'continuity' => [
        'version' => '2026.12.20-p0.1',
        'timeout_ms' => 20000,
        'limits' => [
            'read' => 360,
            'sync' => 240,
            'catalog' => 60,
            'financial' => 90,
            'session' => 30,
            'diagnostics' => 12,
        ],
    ],
    'accounts' => [
        'enabled' => env('POS_MULTI_ACCOUNTS_ENABLED', false),
        'tokens_enabled' => env('POS_ACCOUNT_TOKENS_ENABLED', false),
        'poll_seconds' => 15,
        'requests_per_minute' => 600,
    ],
];
