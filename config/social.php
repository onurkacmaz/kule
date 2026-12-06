<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Social Sign-In Providers
    |--------------------------------------------------------------------------
    |
    | A provider is enabled when both its client id and secret are set. The
    | OAuth app's callback URL is the frontend's (the frontend forwards the
    | code to this API), so it must also be listed in `redirect_uris`.
    |
    */

    'providers' => [
        'google' => [
            'client_id' => env('GOOGLE_CLIENT_ID'),
            'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        ],
        'github' => [
            'client_id' => env('GITHUB_CLIENT_ID'),
            'client_secret' => env('GITHUB_CLIENT_SECRET'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Allowed Redirect URIs
    |--------------------------------------------------------------------------
    |
    | Exact callback URLs a client may ask for, comma separated. Anything else
    | is refused, so this API never sends an authorization code elsewhere.
    |
    */

    'redirect_uris' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('SOCIAL_REDIRECT_URIS', ''))
    ))),

    /*
    | Minutes an OAuth `state` (and its PKCE verifier) stays valid.
    */

    'state_ttl' => (int) env('SOCIAL_STATE_TTL', 10),

];
