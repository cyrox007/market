<?php

return [
    // Owner-approved technical pilot only; no provider is implemented or configured.
    'enabled' => env('INTERIOR_VISUALIZATION_PREPARATION_ENABLED', false),
    'consent_version' => 'room-preparation-pilot-v1',
    'generation' => [
        'enabled' => env('INTERIOR_GENERATION_ENABLED', false),
        'provider' => env('INTERIOR_GENERATION_PROVIDER', ''),
        'workspace' => env('INTERIOR_GENERATION_WORKSPACE', ''),
        'region' => env('INTERIOR_GENERATION_REGION', ''),
        'model' => env('INTERIOR_GENERATION_MODEL', ''),
        'credential_profile' => env('INTERIOR_GENERATION_CREDENTIAL_PROFILE', ''),
        'key' => env('INTERIOR_GENERATION_API_KEY', ''),
        'result_hosts' => env('INTERIOR_GENERATION_RESULT_HOSTS', ''),
        'daily_limit' => (int) env('INTERIOR_GENERATION_DAILY_LIMIT', 0),
    ],
];
