<?php

return [

    /*
    | Where profile data comes from:
    |   fansapi   - live data through the FansAPI REST API (needs FANSAPI_KEY)
    |   simulated - in-process fake upstream with the incident behaviour, for workloads (no network, no credits)
    |   fixture   - tests/Fixtures/{username}.json, for offline demos
    */
    'driver' => env('FANSAPI_DRIVER', 'simulated'),

    'live' => [
        'base_url' => env('FANSAPI_BASE_URL', 'https://app.onlyfansapi.com'),
        'key' => env('FANSAPI_KEY'),
        'account' => env('FANSAPI_ACCOUNT'),
        // Check the path against the FansAPI docs for the "get user/profile by username" endpoint.
        'profile_path' => env('FANSAPI_PROFILE_PATH', '/api/{account}/users/{username}'),
        'timeout' => (int) env('FANSAPI_TIMEOUT', 15),
        'connect_timeout' => (int) env('FANSAPI_CONNECT_TIMEOUT', 5),
    ],

    'refresh' => [
        'queue' => env('PROFILE_QUEUE', 'profiles'),
        'interval_minutes' => (int) env('PROFILE_REFRESH_MINUTES', 60),
        'max_attempts' => (int) env('PROFILE_MAX_ATTEMPTS', 6),
        // Randomized retry delay ("full jitter"): random between 1 and min(cap, base * 2^attempt) seconds.
        'retry_base_seconds' => (int) env('PROFILE_RETRY_BASE', 2),
        'retry_cap_seconds' => (int) env('PROFILE_RETRY_CAP', 120),
    ],

    // Stops one busy account from taking every worker.
    'fairness' => [
        'enabled' => (bool) env('PROFILE_FAIRNESS', true),
        'per_account_concurrency' => (int) env('PROFILE_PER_ACCOUNT_CONCURRENCY', 2),
        'lock_seconds' => 60,
    ],

    // Behaviour of the simulated upstream used by profiles:workload.
    'simulated' => [
        'latency_ms' => (int) env('SIM_LATENCY_MS', 40),
        'busy_account' => env('SIM_BUSY_ACCOUNT', 'busy-agency'),
        'busy_latency_ms' => (int) env('SIM_BUSY_LATENCY_MS', 400),
        'new_format_after' => (int) env('SIM_NEW_FORMAT_AFTER', 30),  // calls before upstream switches to profile.likes
        'rate_429' => (float) env('SIM_RATE_429', 0.15),
        'busy_rate_429' => (float) env('SIM_BUSY_RATE_429', 0.40),
        'rate_500' => (float) env('SIM_RATE_500', 0.08),
        'rate_stale' => (float) env('SIM_RATE_STALE', 0.10),          // served by a lagging replica: older revision
        'rate_bump' => (float) env('SIM_RATE_BUMP', 0.30),            // chance the real profile changes before a call
    ],
];
