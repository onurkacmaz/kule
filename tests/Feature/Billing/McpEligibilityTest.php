<?php

use App\Models\Organization;
use Features\Mcp\Auth\Application\AuthorizeConsent;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Infrastructure\Paddle\PaddleBillable;
use Features\Subscription\Infrastructure\Polar\PolarWebhookSignature;
use Features\Subscription\Shared\Support\McpEligibility;
use Features\Subscription\Shared\Support\SubscriptionPaymentEvidence;
use Features\Subscription\Subscribe\Application\GrantPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['billing.provider' => 'stripe']);
    $this->organization = Organization::factory()->create(['stripe_id' => 'cus_mcp']);
    $this->plan = Plan::factory()->create(['price' => 2900, 'features' => ['mcp-access']]);
    $this->subscription = $this->organization->subscriptions()->create([
        'name' => 'default',
        'plan_id' => $this->plan->id,
        'stripe_id' => 'sub_mcp',
        'stripe_status' => 'active',
    ]);
});

it('requires a paid subscription and recognizes only its own payment', function (): void {
    $eligibility = app(McpEligibility::class);
    $payments = app(SubscriptionPaymentEvidence::class);

    expect($eligibility->allows($this->organization))->toBeFalse();

    $payments->record($this->organization, 'stripe', 'sub_other', 'pay_1', 2900);
    $payments->record($this->organization, 'polar', 'sub_mcp', 'pay_2', 2900);
    $payments->record(Organization::factory()->create(), 'stripe', 'sub_mcp', 'pay_3', 2900);

    expect($eligibility->allows($this->organization))->toBeFalse();

    $payments->record($this->organization, 'stripe', 'sub_mcp', 'pay_4', 0);
    $payments->record($this->organization, 'stripe', null, 'pay_5', 2900);

    expect($eligibility->allows($this->organization))->toBeFalse();

    $payments->record($this->organization, 'stripe', 'sub_mcp', 'pay_6', 2900);

    expect($eligibility->allows($this->organization))->toBeTrue();

    $this->subscription->update(['stripe_status' => 'trialing', 'trial_ends_at' => now()->addDays(14)]);

    expect($eligibility->allows($this->organization))->toBeFalse();

    $this->subscription->update(['stripe_status' => 'active', 'trial_ends_at' => null, 'ends_at' => now()->addMonth()]);

    expect($eligibility->allows($this->organization))->toBeTrue();

    $this->subscription->update(['ends_at' => now()->subDay()]);

    expect($eligibility->allows($this->organization))->toBeFalse();
});

it('requires the plan feature even when the subscription has been paid', function (): void {
    app(SubscriptionPaymentEvidence::class)->record($this->organization, 'stripe', 'sub_mcp', 'pay_1', 2900);
    $this->plan->update(['features' => []]);

    expect(app(McpEligibility::class)->allows($this->organization))->toBeFalse();
});

it('allows manually granted paid plans without a provider payment', function (): void {
    [$owner, $organization] = userInOrganization('owner');
    $subscription = app(GrantPlan::class)($organization, $this->plan);
    $eligibility = app(McpEligibility::class);

    expect($subscription->isLocal())->toBeTrue()
        ->and($eligibility->allows($organization))->toBeTrue()
        ->and(app(AuthorizeConsent::class)->permissions($owner, $organization))->toContain('reports.read');
    $this->assertDatabaseCount('subscription_payment_evidence', 0);

    $this->artisan('subscriptions:reconcile-mcp-payments', ['--organization' => $organization->id])
        ->expectsOutput('Verified: 0. Already recorded: 0. No verified payment: 0. Failed lookups: 0.')
        ->assertSuccessful();
    $this->assertDatabaseCount('subscription_payment_evidence', 0);

    $this->plan->update(['price' => 0]);
    expect($eligibility->allows($organization))->toBeFalse();

    $this->plan->update(['price' => 2900]);
    $subscription->update(['stripe_status' => 'trialing', 'trial_ends_at' => now()->addDays(14)]);
    expect($eligibility->allows($organization))->toBeFalse();
});

function signedMcpStripeInvoice($test, string $type, array $invoice): TestResponse
{
    $secret = 'whsec_mcp_test';
    config(['cashier.webhook.secret' => $secret]);
    $body = json_encode(['type' => $type, 'data' => ['object' => $invoice]], JSON_THROW_ON_ERROR);
    $timestamp = time();
    $signature = hash_hmac('sha256', "{$timestamp}.{$body}", $secret);

    return $test->call('POST', '/stripe/webhook', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
    ], $body);
}

it('captures only a signed Stripe invoice payment for the matching subscription', function (): void {
    $invoice = [
        'id' => 'in_mcp',
        'customer' => $this->organization->stripe_id,
        'parent' => ['subscription_details' => ['subscription' => 'sub_mcp']],
        'amount_paid' => 2900,
        'billing_reason' => 'subscription_create',
    ];

    $this->postJson('/stripe/webhook', ['type' => 'invoice.payment_succeeded', 'data' => ['object' => $invoice]])->assertOk();
    signedMcpStripeInvoice($this, 'payment_intent.succeeded', array_diff_key($invoice, ['parent' => true]))->assertOk();
    signedMcpStripeInvoice($this, 'invoice.payment_succeeded', [...$invoice, 'amount_paid' => 0])->assertOk();

    $this->assertDatabaseCount('subscription_payment_evidence', 0);

    signedMcpStripeInvoice($this, 'invoice.payment_succeeded', $invoice)->assertOk();
    signedMcpStripeInvoice($this, 'invoice.payment_succeeded', $invoice)->assertOk();

    $this->assertDatabaseCount('subscription_payment_evidence', 1);
    expect(app(McpEligibility::class)->allows($this->organization))->toBeTrue();
});

it('captures the signed Paddle amount after credits from its subscription transaction', function (): void {
    config(['cashier.webhook_secret' => 'mcp_paddle_secret']);

    PaddleBillable::of($this->organization)->customer()->create([
        'paddle_id' => 'ctm_mcp',
        'name' => 'Mcp',
        'email' => 'mcp@example.test',
    ]);

    $transaction = [
        'id' => 'txn_mcp',
        'customer_id' => 'ctm_mcp',
        'subscription_id' => 'sub_paddle_mcp',
        'invoice_number' => '123-10001',
        'status' => 'completed',
        'currency_code' => 'USD',
        'billed_at' => now()->toIso8601String(),
    ];

    foreach (['0', '2400'] as $total) {
        $body = json_encode(['event_type' => 'transaction.completed', 'data' => [
            ...$transaction,
            'id' => "txn_mcp_{$total}",
            'details' => ['totals' => ['grand_total' => $total, 'total' => '2900', 'tax' => '0']],
        ]], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}:{$body}", 'mcp_paddle_secret');

        $this->call('POST', '/paddle/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PADDLE_SIGNATURE' => "ts={$timestamp};h1={$signature}",
        ], $body)->assertOk();
    }

    $this->assertDatabaseCount('subscription_payment_evidence', 1);
    $this->assertDatabaseHas('subscription_payment_evidence', [
        'organization_id' => $this->organization->id,
        'provider' => 'paddle',
        'provider_subscription_id' => 'sub_paddle_mcp',
        'amount' => 2400,
    ]);
});

it('captures the signed Polar amount after credits from a paid subscription order', function (): void {
    $secret = 'whsec_'.base64_encode('test-polar-secret');
    config(['services.polar.webhook_secret' => $secret]);

    foreach ([0, 2600] as $amount) {
        $body = json_encode(['type' => 'order.paid', 'data' => [
            'id' => "ord_mcp_{$amount}",
            'paid' => true,
            'billing_reason' => 'subscription_cycle',
            'total_amount' => 2900,
            'due_amount' => $amount,
            'currency' => 'usd',
            'subscription_id' => 'sub_polar_mcp',
            'customer' => ['external_id' => $this->organization->id],
        ]], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $delivery = "msg_mcp_{$amount}";

        $this->call('POST', '/polar/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_WEBHOOK_ID' => $delivery,
            'HTTP_WEBHOOK_TIMESTAMP' => (string) $timestamp,
            'HTTP_WEBHOOK_SIGNATURE' => PolarWebhookSignature::sign($delivery, $timestamp, $body, $secret),
        ], $body)->assertAccepted();
    }

    $this->assertDatabaseCount('subscription_payment_evidence', 1);
    $this->assertDatabaseHas('subscription_payment_evidence', [
        'organization_id' => $this->organization->id,
        'provider' => 'polar',
        'provider_subscription_id' => 'sub_polar_mcp',
        'amount' => 2600,
    ]);
});
