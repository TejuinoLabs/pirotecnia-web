<?php

return [
    'delivery_tracking_enabled' => env('PUBLIC_REQUEST_DELIVERY_TRACKING_ENABLED', true),
    'collaboration_enabled' => env('PUBLIC_REQUEST_COLLABORATION_ENABLED', true),
    'reminder_minutes' => (int) env('PUBLIC_REQUEST_REMINDER_MINUTES', 15),
    'access_minutes' => 480,
];
