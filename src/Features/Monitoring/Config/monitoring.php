<?php

use Features\Monitoring\Shared\Support\CheckRegions;

return [

    /*
    |--------------------------------------------------------------------------
    | Checks
    |--------------------------------------------------------------------------
    */

    'user_agent' => env('MONITORING_USER_AGENT', 'Kule/1.0 (+https://kule.watch)'),

    /*
    | Where checks run from, as "id=Name" pairs: e.g.
    | MONITORING_REGIONS="eu=Europe (Frankfurt),us=United States (Virginia)".
    | Each region needs a queue worker for "checks-<id>" deployed there.
    | Empty: one region, the default queue.
    */
    'regions' => CheckRegions::parse(env('MONITORING_REGIONS')),

    /*
    | How ping monitors send ICMP echo requests: through an unprivileged ICMP
    | socket (the sockets extension, with net.ipv4.ping_group_range allowing
    | the PHP user), or else the ping executable. The monitor type is only
    | offered when one of them works; `php artisan monitors:diagnose-ping`
    | tells which. An empty binary or false sockets turns that way off.
    */
    'ping_sockets' => (bool) env('MONITORING_PING_SOCKETS', true),
    'ping_binary' => env('MONITORING_PING_BINARY', 'ping'),

    /*
    | The browser runner container (kule/browser-runner) that loads pages in
    | headless Chromium for browser monitors. Empty URL: browser monitors are
    | disabled and the type is not offered. Reachable from the Laravel network
    | only, authenticated by the shared token.
    */
    'browser' => [
        'url' => env('BROWSER_RUNNER_URL', ''),
        'token' => env('BROWSER_RUNNER_TOKEN', ''),
    ],

    // Number of due monitors dispatched per scheduler run.
    'dispatch_batch_size' => (int) env('MONITORING_DISPATCH_BATCH_SIZE', 500),

    // Seconds the public status page is cached for.
    'status_page_cache_seconds' => (int) env('MONITORING_STATUS_PAGE_CACHE_SECONDS', 30),

    /*
    |--------------------------------------------------------------------------
    | Notification Channels
    |--------------------------------------------------------------------------
    |
    | Hosts the chat webhooks of each channel type must point to, so a channel
    | cannot be used to send requests anywhere else.
    |
    */

    'channel_hosts' => [
        'slack' => ['hooks.slack.com'],
        'discord' => ['discord.com', 'discordapp.com', 'ptb.discord.com', 'canary.discord.com'],
        // Teams workflows (Power Automate) and the older Office 365 connectors.
        'teams' => ['*.webhook.office.com', '*.logic.azure.com', '*.powerplatform.com', '*.api.powerplatform.com'],
        'google_chat' => ['chat.googleapis.com'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Web Push
    |--------------------------------------------------------------------------
    |
    | Browser alerts through the PWA service worker. The VAPID keys sign the
    | push messages; `php artisan webpush:keys` generates the pair and the env
    | vars below hold it. Without them the push channel stays hidden and refused.
    |
    */

    'webpush' => [
        'public_key' => env('WEBPUSH_VAPID_PUBLIC_KEY'),
        'private_key' => env('WEBPUSH_VAPID_PRIVATE_KEY'),
        'subject' => env('WEBPUSH_SUBJECT', 'mailto:alerts@kule.watch'),
    ],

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
        'browser_monitors' => 0,
        'status_pages' => 1,
        'min_interval_seconds' => 300,
        'check_retention_days' => 7,
        'notification_channels' => 3,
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
            'limits' => ['monitors' => 3, 'browser_monitors' => 0, 'status_pages' => 1, 'min_interval_seconds' => 300, 'check_retention_days' => 7, 'notification_channels' => 3],
            'features' => [],
        ],
        'pro-monthly' => [
            'limits' => ['monitors' => 50, 'browser_monitors' => 3, 'status_pages' => 10, 'min_interval_seconds' => 30, 'check_retention_days' => 90, 'notification_channels' => 25],
            'features' => ['heartbeat-monitors', 'browser-checks', 'multi-step-checks', 'status-page-branding', 'status-page-custom-domain', 'advanced-alert-channels', 'status-page-subscribers', 'status-page-private', 'ai-incident-summary'],
        ],
        'pro-yearly' => [
            'limits' => ['monitors' => 50, 'browser_monitors' => 3, 'status_pages' => 10, 'min_interval_seconds' => 30, 'check_retention_days' => 90, 'notification_channels' => 25],
            'features' => ['heartbeat-monitors', 'browser-checks', 'multi-step-checks', 'status-page-branding', 'status-page-custom-domain', 'advanced-alert-channels', 'status-page-subscribers', 'status-page-private', 'ai-incident-summary'],
        ],
        'self-hosted' => [
            'limits' => ['monitors' => -1, 'browser_monitors' => -1, 'status_pages' => -1, 'min_interval_seconds' => 30, 'check_retention_days' => 365, 'notification_channels' => -1],
            // No custom domains: the self-hosted stack serves status pages on its own domain only.
            'features' => ['heartbeat-monitors', 'browser-checks', 'multi-step-checks', 'status-page-branding', 'advanced-alert-channels', 'status-page-subscribers', 'status-page-private', 'ai-incident-summary'],
        ],
    ],

];
