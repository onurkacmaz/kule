<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'stripe' => [
        'key' => env('STRIPE_KEY'),
        'secret' => env('STRIPE_SECRET'),
        'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
        // Where the Customer Portal sends people back, on FRONTEND_URL.
        'portal_return_path' => env('STRIPE_PORTAL_RETURN_PATH', '/settings/billing'),
    ],

    'polar' => [
        // An organization access token (Polar > Settings > Developers).
        'access_token' => env('POLAR_ACCESS_TOKEN'),
        // The secret of the webhook endpoint pointing to /polar/webhook.
        'webhook_secret' => env('POLAR_WEBHOOK_SECRET'),
        'sandbox' => (bool) env('POLAR_SANDBOX', false),
        // Polar's API is versioned by date; requests and webhooks are pinned
        // to this one. Keep it on the version set on the webhook endpoint.
        'api_version' => env('POLAR_API_VERSION', '2026-10'),
    ],

    // Kule monitors itself: the scheduler queues a job every minute and the
    // job pings this heartbeat URL, so a stopped scheduler or a stuck queue
    // worker shows up as a missed heartbeat. Unset: nothing is scheduled.
    'self_monitoring' => [
        'heartbeat_url' => env('KULE_SELF_HEARTBEAT_URL'),
    ],

];
