<?php

use App\Models\Organization;
use Features\Mcp\Auth\Application\AuthorizeConsent;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Shared\Support\SubscriptionPaymentEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['billing.provider' => 'stripe']);
    [$this->owner, $this->organization] = userInOrganization('owner');
    [$this->member] = userInOrganization('member', $this->organization);
    $plan = Plan::factory()->create(['price' => 2900, 'features' => ['mcp-access']]);
    $this->subscription = $this->organization->subscriptions()->create([
        'name' => 'default',
        'plan_id' => $plan->id,
        'stripe_id' => 'sub_consent',
        'stripe_status' => 'active',
    ]);
    app(SubscriptionPaymentEvidence::class)->record($this->organization, 'stripe', 'sub_consent', 'inv_consent', 2900);
    $this->consent = app(AuthorizeConsent::class);
});

it('offers permissions for the current organization role', function () {
    expect($this->consent->permissions($this->member, $this->organization))
        ->toContain('monitors.read', 'reports.read')->not->toContain('monitors.write', 'billing.write')
        ->and($this->consent->permissions($this->owner, $this->organization))
        ->toContain('monitors.read', 'reports.read', 'monitors.write', 'billing.write');
});

it('requires a selected permission set within the current role', function () {
    expect(fn () => $this->consent->approve(
        $this->member, $this->organization->id, (string) Str::uuid(), 'client', 'Test client', ['monitors.write'],
    ))->toThrow(fn (HttpException $error) => expect($error->getStatusCode())->toBe(403));

    expect(fn () => $this->consent->approve(
        $this->owner, $this->organization->id, (string) Str::uuid(), 'client', 'Test client', ['unknown.write'],
    ))->toThrow(fn (HttpException $error) => expect($error->getStatusCode())->toBe(403));

    $this->assertDatabaseCount('mcp_connections', 0);
});

it('commits only selected scopes and consumes each authorization transaction once', function () {
    $transactionId = (string) Str::uuid();
    $connection = $this->consent->approve(
        $this->member, $this->organization->id, $transactionId, 'client', 'Test client', ['reports.read'],
    );

    expect($connection)
        ->toBeInstanceOf(McpConnection::class)
        ->and($connection->organization_id)->toBe($this->organization->id)
        ->and($connection->user_id)->toBe($this->member->id)
        ->and($connection->permissions)->toBe(['reports.read']);

    expect(fn () => $this->consent->approve(
        $this->owner, $this->organization->id, $transactionId, 'client', 'Test client', ['monitors.write'],
    ))->toThrow(fn (HttpException $error) => expect($error->getStatusCode())->toBe(409));

    $second = $this->consent->approve(
        $this->member, $this->organization->id, (string) Str::uuid(), 'client', 'Test client', ['monitors.read'],
    );

    expect($second->id)->not->toBe($connection->id);
    $this->assertDatabaseCount('mcp_connections', 2);
});

it('rejects approval without active membership or a verified paid period', function () {
    $otherOrganization = Organization::factory()->create();

    expect(fn () => $this->consent->permissions($this->member, $otherOrganization))
        ->toThrow(fn (HttpException $error) => expect($error->getStatusCode())->toBe(403));

    $this->subscription->update(['ends_at' => now()->subDay()]);

    expect(fn () => $this->consent->permissions($this->member, $this->organization))
        ->toThrow(fn (HttpException $error) => expect($error->getStatusCode())->toBe(402));

    $this->assertDatabaseCount('mcp_connections', 0);
});
