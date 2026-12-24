<?php

return [
    'enabled' => (bool) env('REGISTRATION_FLOW_ENABLED', false),
    'privacy_version' => env('REGISTRATION_PRIVACY_VERSION'),
    'terms_version' => env('REGISTRATION_TERMS_VERSION'),
    // The pending draft expires unless the later verification flow renews it.
    'pending_ttl_seconds' => (int) env('REGISTRATION_PENDING_TTL', 600),
    'resend_cooldown_seconds' => (int) env('REGISTRATION_RESEND_COOLDOWN', 60),
    'verified_ttl_seconds' => (int) env('REGISTRATION_VERIFIED_TTL', 1200),
    'max_code_attempts' => (int) env('REGISTRATION_MAX_CODE_ATTEMPTS', 5),
    'max_lifetime_seconds' => (int) env('REGISTRATION_MAX_LIFETIME', 3600),
];
