<?php

return [
    'timezone' => env('EVENT_OPERATIONS_TIMEZONE', 'America/Mexico_City'),
    'push_enabled' => env('EVENT_OPERATIONS_PUSH_ENABLED', false),
    'collection_reminder_hours' => 12,
    'collection_escalation_hours' => 24,
    'intake_reminder_hours' => 12,
    'intake_escalation_hours' => 24,
    'transfer_expiry_hours' => 12,
    'high_value_threshold_cents' => 100000,
];
