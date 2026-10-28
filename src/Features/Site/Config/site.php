<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Public pages of the API host
    |--------------------------------------------------------------------------
    |
    | The API host serves a product page at / and the Paddle checkout page, so
    | it does not answer 404 to a visitor or to Paddle's website review. Their
    | links point to the main site; the frontend URL is the main site.
    |
    */

    'url' => rtrim((string) (env('SITE_URL') ?: env('FRONTEND_URL') ?: env('FE_URL') ?: 'https://kule.watch'), '/'),

    'contact_email' => env('SITE_CONTACT_EMAIL') ?: 'contact@kule.watch',

];
