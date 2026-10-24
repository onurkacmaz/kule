<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Checks
    |--------------------------------------------------------------------------
    */

    'user_agent' => env('MONITORING_USER_AGENT', 'Kule/1.0 (+https://kule.watch)'),

    // Number of due monitors dispatched per scheduler run.
    'dispatch_batch_size' => (int) env('MONITORING_DISPATCH_BATCH_SIZE', 500),

    // Seconds the public status page is cached for.
    'status_page_cache_seconds' => (int) env('MONITORING_STATUS_PAGE_CACHE_SECONDS', 30),

    /*
    |--------------------------------------------------------------------------
    | Plan Limits
    |--------------------------------------------------------------------------
    |
    | Fallback limits used when the organization's plan does not define one
    | (or the organization has no subscription). Negative values mean
    | "unlimited".
    |
    */

    'defaults' => [
        'monitors' => 3,
        'status_pages' => 1,
        'min_interval_seconds' => 300,
        'check_retention_days' => 7,
    ],

    /*
    |--------------------------------------------------------------------------
    | Plan Catalogue
    |--------------------------------------------------------------------------
    |
    | Limits and features merged into the boilerplate's plans (by slug) by
    | the MonitoringSeeder.
    |
    */

    'plans' => [
        'free' => [
            'limits' => ['monitors' => 3, 'status_pages' => 1, 'min_interval_seconds' => 300, 'check_retention_days' => 7],
            'features' => [],
        ],
        'pro-monthly' => [
            'limits' => ['monitors' => 50, 'status_pages' => 10, 'min_interval_seconds' => 30, 'check_retention_days' => 90],
            'features' => ['heartbeat-monitors', 'status-page-branding', 'status-page-custom-domain'],
        ],
        'pro-yearly' => [
            'limits' => ['monitors' => 50, 'status_pages' => 10, 'min_interval_seconds' => 30, 'check_retention_days' => 90],
            'features' => ['heartbeat-monitors', 'status-page-branding', 'status-page-custom-domain'],
        ],
    ],

];
