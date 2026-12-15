<?php

use App\Models\Organization;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Infrastructure\Paddle\PaddleBillable;
use Features\Subscription\Infrastructure\Polar\PolarSubscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->organization = Organization::factory()->create(['stripe_id' => 'cus_mcp']);
    $this->plan = Plan::factory()->create(['price' => 2900, 'features' => ['mcp-access']]);
    Http::preventStrayRequests();
});

it('paginates verified Paddle history and ignores unrelated and credited transactions', function (): void {
    config(['billing.provider' => 'paddle', 'cashier.api_key' => 'pdl_history_test', 'cashier.sandbox' => true]);
    $billable = PaddleBillable::of($this->organization);
    $billable->customer()->create([
        'paddle_id' => 'ctm_mcp', 'name' => 'MCP', 'email' => 'mcp@example.test',
    ]);
    $billable->subscriptions()->create([
        'type' => 'default', 'paddle_id' => 'sub_mcp', 'status' => 'active', 'plan_id' => $this->plan->id,
    ]);

    $transaction = fn (string $id, string $amount, array $overrides = []) => [
        'id' => $id, 'status' => 'completed', 'origin' => 'subscription_recurring',
        'customer_id' => 'ctm_mcp', 'subscription_id' => 'sub_mcp',
        'details' => ['totals' => ['grand_total' => $amount, 'total' => '2900']],
        ...$overrides,
    ];

    $firstPage = [
        'data' => [
            $transaction('txn_other', '2900', ['customer_id' => 'ctm_other']),
            $transaction('txn_other_sub', '2900', ['subscription_id' => 'sub_other']),
            $transaction('txn_one_off', '2900', ['origin' => 'subscription_charge']),
            $transaction('txn_credit', '0'),
        ],
        'meta' => ['pagination' => ['has_more' => true, 'next' => 'https://different.example/transactions?after=txn_credit']],
    ];
    $lastPage = [
        'data' => [$transaction('txn_paid', '2400')],
        'meta' => ['pagination' => ['has_more' => false]],
    ];

    Http::fake(fn (Request $request) => Http::response(str_contains($request->url(), 'after=txn_credit') ? $lastPage : $firstPage));

    $command = 'subscriptions:reconcile-mcp-payments';
    $arguments = ['--organization' => $this->organization->id];
    $this->artisan($command, [...$arguments, '--dry-run' => true])->expectsOutputToContain('Verified: 1.')->assertSuccessful();
    $this->assertDatabaseCount('subscription_payment_evidence', 0);
    $this->artisan($command, $arguments)->expectsOutputToContain('Verified: 1.')->assertSuccessful();
    $this->artisan($command, $arguments)->expectsOutputToContain('Already recorded: 1.')->assertSuccessful();

    $this->assertDatabaseCount('subscription_payment_evidence', 1);
    $this->assertDatabaseHas('subscription_payment_evidence', [
        'organization_id' => $this->organization->id, 'provider' => 'paddle',
        'provider_payment_id' => 'txn_paid', 'amount' => 2400,
    ]);
    Http::assertSentCount(4);
    foreach (Http::recorded() as [$request]) {
        expect($request->url())->toStartWith('https://sandbox-api.paddle.com/transactions?');
        expect($request->hasHeader('Authorization', 'Bearer pdl_history_test'))->toBeTrue();
    }
});

it('reconciles only paid positive Polar subscription orders for the linked customer', function (): void {
    config(['billing.provider' => 'polar', 'services.polar.access_token' => 'polar_history_test', 'services.polar.sandbox' => true]);
    PolarSubscription::query()->create([
        'organization_id' => $this->organization->id, 'plan_id' => $this->plan->id,
        'polar_id' => 'sub_mcp', 'polar_customer_id' => 'cus_mcp', 'status' => 'active',
    ]);

    $valid = [
        'id' => 'order_paid', 'subscription_id' => 'sub_mcp', 'customer_id' => 'cus_mcp',
        'status' => 'paid', 'paid' => true, 'due_amount' => 2600, 'billing_reason' => 'subscription_cycle',
    ];
    Http::fakeSequence('sandbox-api.polar.sh/v1/orders/*')
        ->push([
            'items' => [
                [...$valid, 'id' => 'order_credit', 'due_amount' => 0],
                [...$valid, 'id' => 'order_one_off', 'billing_reason' => 'purchase'],
            ],
            'pagination' => ['max_page' => 2],
        ])
        ->push(['items' => [$valid], 'pagination' => ['max_page' => 2]]);

    $this->artisan('subscriptions:reconcile-mcp-payments')->expectsOutputToContain('Verified: 1.')->assertSuccessful();

    $this->assertDatabaseCount('subscription_payment_evidence', 1);
    $this->assertDatabaseHas('subscription_payment_evidence', [
        'organization_id' => $this->organization->id, 'provider' => 'polar',
        'provider_payment_id' => 'order_paid', 'amount' => 2600,
    ]);
    Http::assertSent(fn (Request $request) => $request['customer_id'] === 'cus_mcp'
        && (string) $request['page'] === '2'
        && $request->hasHeader('Authorization', 'Bearer polar_history_test'));
});

it('verifies historical Stripe invoice settlement against Stripe payment records', function (): void {
    config(['billing.provider' => 'stripe', 'cashier.secret' => 'sk_test_mcp']);
    $this->organization->subscriptions()->create([
        'name' => 'default', 'plan_id' => $this->plan->id, 'stripe_id' => 'sub_mcp', 'stripe_status' => 'active',
    ]);
    $invoice = [
        'object' => 'invoice', 'customer' => 'cus_mcp', 'status' => 'paid', 'amount_paid' => 2900,
        'billing_reason' => 'subscription_cycle', 'subscription' => 'sub_mcp',
    ];
    $list = fn (string $url, array $data) => [
        json_encode(['object' => 'list', 'url' => $url, 'data' => $data, 'has_more' => false], JSON_THROW_ON_ERROR),
        200,
        [],
    ];
    $client = Mockery::mock(ClientInterface::class);
    $client->shouldReceive('request')->once()->withArgs(fn ($method, $url, $headers, $params) => str_ends_with($url, '/v1/invoices')
        && $params['customer'] === 'cus_mcp' && $params['subscription'] === 'sub_mcp')
        ->andReturn($list('/v1/invoices', [
            [...$invoice, 'id' => 'in_out_of_band'],
            [...$invoice, 'id' => 'in_paid'],
        ]));
    $client->shouldReceive('request')->once()->withArgs(fn ($method, $url, $headers, $params) => str_ends_with($url, '/v1/invoice_payments')
        && $params['invoice'] === 'in_out_of_band')->andReturn($list('/v1/invoice_payments', []));
    $client->shouldReceive('request')->once()->withArgs(fn ($method, $url, $headers, $params) => str_ends_with($url, '/v1/invoice_payments')
        && $params['invoice'] === 'in_paid')->andReturn($list('/v1/invoice_payments', [[
            'object' => 'invoice_payment', 'id' => 'inpay_1', 'invoice' => 'in_paid', 'status' => 'paid',
            'amount_paid' => 2800, 'payment' => ['type' => 'payment_intent', 'payment_intent' => 'pi_payment'],
        ]]));
    $originalClient = ApiRequestor::httpClient();
    ApiRequestor::setHttpClient($client);

    try {
        $this->artisan('subscriptions:reconcile-mcp-payments')->expectsOutputToContain('Verified: 1.')->assertSuccessful();
    } finally {
        ApiRequestor::setHttpClient($originalClient);
    }

    $this->assertDatabaseCount('subscription_payment_evidence', 1);
    $this->assertDatabaseHas('subscription_payment_evidence', [
        'organization_id' => $this->organization->id, 'provider' => 'stripe',
        'provider_payment_id' => 'in_paid', 'amount' => 2800,
    ]);
});
