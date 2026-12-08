<?php

return [
    // The pending draft expires unless the later verification flow renews it.
    'pending_ttl_seconds' => (int) env('REGISTRATION_PENDING_TTL', 600),
    'max_lifetime_seconds' => (int) env('REGISTRATION_MAX_LIFETIME', 3600),
];
