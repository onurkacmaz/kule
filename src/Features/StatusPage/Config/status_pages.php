<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Custom Domains
    |--------------------------------------------------------------------------
    |
    | Pro organizations can serve a status page on their own domain, such as
    | status.example.com. They prove they own it with a TXT record and point
    | it at the frontend with a CNAME record; the provisioner then has the
    | hosting provider route it and issue its certificate.
    |
    */

    'custom_domains' => [

        // Where customers point their domain. Defaults to the host of FRONTEND_URL.
        'cname_target' => env('STATUS_PAGE_DOMAIN_CNAME_TARGET'),

        // Name of the ownership record: <prefix>.status.example.com.
        'challenge_prefix' => env('STATUS_PAGE_DOMAIN_CHALLENGE_PREFIX', '_kule-challenge'),

        // Domains that cannot be claimed, with their subdomains. The hosts of
        // APP_URL and FRONTEND_URL are always reserved.
        'reserved' => array_values(array_filter(array_map('trim', explode(',', (string) env('STATUS_PAGE_RESERVED_DOMAINS', 'kule.watch'))))),

        // Hours a domain may wait for its DNS records before it is marked as failed.
        'verification_hours' => (int) env('STATUS_PAGE_DOMAIN_VERIFICATION_HOURS', 72),

        // "laravel_cloud" adds the domains to the frontend's Laravel Cloud
        // environment. "none" leaves routing and certificates to the
        // infrastructure (e.g. a reverse proxy with on-demand TLS).
        'provisioner' => env('STATUS_PAGE_DOMAIN_PROVISIONER', 'none'),

        // Shared secret of /internal/tls-allowed, the check our Caddy makes before issuing a certificate.
        'tls_ask_token' => env('TLS_ASK_TOKEN'),

        'laravel_cloud' => [
            'base_url' => env('LARAVEL_CLOUD_API_URL', 'https://cloud.laravel.com/api'),
            'token' => env('LARAVEL_CLOUD_API_TOKEN'),
            // The environment serving the frontend, which receives the domains.
            'environment' => env('LARAVEL_CLOUD_ENVIRONMENT_ID'),
        ],

    ],

];
