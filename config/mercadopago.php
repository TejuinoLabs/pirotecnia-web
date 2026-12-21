<?php

return [
    'enabled' => env('MERCADOPAGO_ENABLED', false),
    'access_token' => env('MERCADOPAGO_ACCESS_TOKEN'),
    'webhook_secret' => env('MERCADOPAGO_WEBHOOK_SECRET'),
    'seller_id' => env('MERCADOPAGO_SELLER_ID'),
];
