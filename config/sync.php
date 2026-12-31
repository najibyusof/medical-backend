<?php

return [
    // How long a mobile cache stays "current" before the app must re-sync.
    'cache_ttl_hours' => (int) env('OFFLINE_CACHE_TTL_HOURS', 72),
    // How long offline access is allowed before re-authentication is required.
    'reauth_hours' => (int) env('OFFLINE_REAUTH_HOURS', 168),
];
