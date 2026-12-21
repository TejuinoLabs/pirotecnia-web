<?php

return [
    'pos_enabled' => env('MERCADOPAGO_POS_ENABLED', false),
    'pos_expiration_minutes' => max(1, min(175200, (int) env('MERCADOPAGO_POS_EXPIRATION_MINUTES', 15))),
    'pos_polling_interval' => max(5, min(60, (int) env('MERCADOPAGO_POS_POLLING_INTERVAL', 5))),
    'enabled' => env('MERCADOPAGO_ENABLED', false),
    'access_token' => env('MERCADOPAGO_ACCESS_TOKEN'),
    'webhook_secret' => env('MERCADOPAGO_WEBHOOK_SECRET'),
    'seller_id' => env('MERCADOPAGO_SELLER_ID'),
];
