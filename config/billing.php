<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Payment provider
    |--------------------------------------------------------------------------
    |
    | The provider paid plans are billed with: "stripe" (Laravel Cashier) or
    | "paddle" (Laravel Cashier Paddle). Free plans never reach a provider.
    | Pick one before the first paid subscription: subscriptions are not
    | moved from one provider to the other.
    |
    */

    'provider' => env('BILLING_PROVIDER', 'stripe'),

    /*
    |--------------------------------------------------------------------------
    | Paid plans
    |--------------------------------------------------------------------------
    |
    | Off while the provider's account is not live: paid plans are listed as
    | coming soon and cannot be subscribed to. STRIPE_PAID_PLANS_ENABLED is
    | the former name of BILLING_PAID_PLANS_ENABLED and still works.
    |
    */

    'paid_plans_enabled' => (bool) env('BILLING_PAID_PLANS_ENABLED', env('STRIPE_PAID_PLANS_ENABLED', true)),

];
