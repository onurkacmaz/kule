<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Payment provider
    |--------------------------------------------------------------------------
    |
    | The provider paid plans are billed with: "stripe" (Laravel Cashier),
    | "paddle" (Laravel Cashier Paddle) or "polar" (Polar's API). Free plans
    | never reach a provider.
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

    /*
    |--------------------------------------------------------------------------
    | Payment grace period
    |--------------------------------------------------------------------------
    |
    | Days a paid subscription keeps its plan after a renewal payment fails
    | (it is "past due"), while the provider retries the payment and the
    | customer updates their card. Limits, features and premium routes stay
    | as they were; once the days are over the organization falls back to
    | the free limits until the payment goes through. 0 drops the plan as
    | soon as a payment fails.
    |
    */

    'past_due_grace_days' => (int) env('BILLING_PAST_DUE_GRACE_DAYS', 7),

    /*
    |--------------------------------------------------------------------------
    | Self-hosted
    |--------------------------------------------------------------------------
    |
    | On a self-hosted instance the plan seeder adds a "self-hosted" plan with
    | no resource caps and every feature, and new organizations start on it
    | instead of the free plan. Leave it off on the hosted service.
    |
    */

    'self_hosted' => (bool) env('KULE_SELF_HOSTED', false),

];
