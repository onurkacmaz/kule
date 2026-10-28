<?php

use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Shared\Enums\PlanInterval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config(['site.url' => 'https://kule.watch', 'site.contact_email' => 'contact@kule.watch', 'app.name' => 'Kule']);
});

it('describes the product on the API host', function (): void {
    Plan::factory()->create(['name' => 'Free', 'price' => 0, 'trial_days' => 0, 'interval' => PlanInterval::MONTHLY]);
    Plan::factory()->create(['name' => 'Pro', 'price' => 2900, 'currency' => 'USD', 'trial_days' => 14, 'interval' => PlanInterval::MONTHLY]);
    Plan::factory()->create(['name' => 'Pro (yearly)', 'price' => 29000, 'currency' => 'USD', 'trial_days' => 14, 'interval' => PlanInterval::YEARLY]);
    Plan::factory()->create(['name' => 'Retired', 'price' => 9900, 'is_active' => false]);

    $this->get('/')
        ->assertOk()
        ->assertHeader('Content-Type', 'text/html; charset=utf-8')
        ->assertSee('Kule')
        ->assertSee('Uptime monitoring for websites, APIs and cron jobs')
        ->assertSee('USD 29.00 per month, 14-day free trial')
        ->assertSee('USD 290.00 per year, 14-day free trial')
        ->assertSee('Free forever')
        ->assertDontSee('Retired')
        ->assertSee('merchant of record')
        ->assertSee('href="https://kule.watch/terms"', false)
        ->assertSee('href="https://kule.watch/privacy"', false)
        ->assertSee('href="https://kule.watch/refunds"', false)
        ->assertSee('href="https://kule.watch/contact"', false)
        ->assertSee('href="https://kule.watch/pricing"', false)
        ->assertSee('mailto:contact@kule.watch', false);
});

it('serves a real checkout page that still opens Paddle Checkout', function (): void {
    config(['cashier.client_side_token' => 'live_token', 'cashier.sandbox' => false]);

    $this->get('/paddle/checkout?_ptxn=txn_1')
        ->assertOk()
        ->assertSee('Kule checkout')
        ->assertSee('uptime monitoring for websites, APIs and cron jobs')
        ->assertSee('cdn.paddle.com/paddle/v2/paddle.js', false)
        ->assertSee('Paddle.Initialize(', false)
        ->assertSee('live_token', false)
        ->assertDontSee("Paddle.Environment.set('sandbox')", false)
        ->assertSee('href="https://kule.watch/terms"', false)
        ->assertSee('href="https://kule.watch/privacy"', false)
        ->assertSee('href="https://kule.watch/refunds"', false)
        ->assertSee('href="https://kule.watch/contact"', false);
});
