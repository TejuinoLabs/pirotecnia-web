<?php

return [
    'api_key' => env('INVENTORY_AI_API_KEY'),
    'model' => env('INVENTORY_AI_MODEL', 'gpt-4.1-mini'),
    'transcription_model' => env('INVENTORY_AI_TRANSCRIPTION_MODEL', 'gpt-4o-mini-transcribe'),
    'timeout' => 45,
    'draft_retention_days' => (int) env('INVENTORY_DRAFT_RETENTION_DAYS', 30),
];
