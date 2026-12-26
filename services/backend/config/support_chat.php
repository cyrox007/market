<?php

return [
    'synthetic_experiment_enabled' => env('SUPPORT_CHAT_SYNTHETIC_EXPERIMENT_ENABLED', false),
    'dataset_labeling_enabled' => env('SUPPORT_CHAT_DATASET_LABELING_ENABLED', false),
    'behavior_shadow_enabled' => env('SUPPORT_CHAT_BEHAVIOR_SHADOW_ENABLED', false),
    'review_sla_minutes' => env('SUPPORT_CHAT_REVIEW_SLA_MINUTES', 20),
    'quarantine_days' => env('SUPPORT_CHAT_QUARANTINE_DAYS', 7),
    'long_poll_seconds' => env('SUPPORT_CHAT_LONG_POLL_SECONDS', 15),
    'long_poll_store' => env('SUPPORT_CHAT_LONG_POLL_STORE'),
    'long_poll_worker_budget' => env('SUPPORT_CHAT_LONG_POLL_WORKER_BUDGET', 4),
    'long_poll_max_waiters' => env('SUPPORT_CHAT_LONG_POLL_MAX_WAITERS', 1),
];
