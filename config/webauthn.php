<?php

use Illuminate\Support\Str;

$origins = array_values(array_filter(array_map('trim', explode(',', (string) env('WEBAUTHN_ORIGINS', '')))));

return [

    /*
    |--------------------------------------------------------------------------
    | Relying party
    |--------------------------------------------------------------------------
    |
    | Passkeys are bound to the relying party id: the domain the browser shows
    | when the person signs in, not the API host. When the frontend runs on
    | example.com and the API on api.example.com, set WEBAUTHN_RP_ID to
    | example.com. Changing it later makes every registered passkey unusable.
    |
    */

    'rp_id' => env('WEBAUTHN_RP_ID', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST) ?: 'localhost'),

    'rp_name' => env('WEBAUTHN_RP_NAME', env('APP_NAME', 'Laravel')),

    /*
    |--------------------------------------------------------------------------
    | Allowed origins
    |--------------------------------------------------------------------------
    |
    | The exact origins (scheme, host and port) the browser may sign from,
    | comma-separated, e.g. "https://example.com". Defaults to the frontend URL.
    |
    */

    'origins' => $origins !== [] ? $origins : [Str::of((string) env('FRONTEND_URL', env('FE_URL', 'http://localhost:3000')))->rtrim('/')->toString()],

    // Minutes a registration or sign-in challenge stays valid.
    'challenge_ttl' => (int) env('WEBAUTHN_CHALLENGE_TTL', 5),

];
