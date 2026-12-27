<?php

return [
    'organization_key' => env('PAYMENT_ORGANIZATION_KEY', 'san-rafael'),
    'environment' => env('MERCADOPAGO_ENVIRONMENT', 'test'),
    'oauth_client_id' => env('MERCADOPAGO_CLIENT_ID'),
    'oauth_client_secret' => env('MERCADOPAGO_CLIENT_SECRET'),
    'oauth_redirect_uri' => env('MERCADOPAGO_REDIRECT_URI'),
    'point_enabled' => env('MERCADOPAGO_POINT_ENABLED', false),
    'production_authorized' => env('MERCADOPAGO_PRODUCTION_AUTHORIZED', false),
    'pos_enabled' => env('MERCADOPAGO_POS_ENABLED', false),
    'pos_expiration_minutes' => max(1, min(175200, (int) env('MERCADOPAGO_POS_EXPIRATION_MINUTES', 15))),
    'pos_polling_interval' => max(5, min(60, (int) env('MERCADOPAGO_POS_POLLING_INTERVAL', 5))),
    'enabled' => env('MERCADOPAGO_ENABLED', false),
    'access_token' => env('MERCADOPAGO_ACCESS_TOKEN'),
    'oauth_webhook_secret' => env('MERCADOPAGO_OAUTH_WEBHOOK_SECRET'),
    'webhook_secret' => env('MERCADOPAGO_WEBHOOK_SECRET'),
    'seller_id' => env('MERCADOPAGO_SELLER_ID'),
];
