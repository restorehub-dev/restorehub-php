<?php

return [
    'api_key' => env('RESTOREHUB_API_KEY'),
    'base_url' => env('RESTOREHUB_BASE_URL', 'https://api.restorehub.net/api/v1'),
    'max_retries' => (int) env('RESTOREHUB_MAX_RETRIES', 3),
    'webhook_secret' => env('RESTOREHUB_WEBHOOK_SECRET'),
    'webhook_tolerance' => (int) env('RESTOREHUB_WEBHOOK_TOLERANCE', 300),
];
