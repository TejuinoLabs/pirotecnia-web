<?php

return [
    // A deployment has one organization. Never accept an organization from the browser.
    'organization' => env('PURCHASE_CAPTURE_ORGANIZATION', 'san-rafael'),
    'vision_enabled' => env('PURCHASE_CAPTURE_VISION_ENABLED', false),
];
