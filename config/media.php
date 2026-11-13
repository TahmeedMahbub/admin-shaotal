<?php

return [
    'storefront_url' => env('STOREFRONT_URL'),
    'admin_url' => env('ADMIN_URL'),

    // Hosts that are ours: classified as "Local" and allowed to resolve to private IPs (e.g. *.test on Laragon).
    // Everything else must resolve to a public address (SSRF guard in PageFetcher).
    'extra_local_hosts' => ['localhost', '127.0.0.1'],

    // A URL checked within this many minutes is not fetched again unless the admin forces a retry.
    'health_ttl_minutes' => 15,

    'per_page_options' => [25, 50, 100, 200],
    'default_per_page' => 50,

    // Images handled per HTTP request (the page loops until the selection is done).
    'migrate_chunk' => 4,
    'bulk_check_chunk' => 8,

    'ai_timeout' => 120,
    'ai_max_prompt' => 1000,
];
