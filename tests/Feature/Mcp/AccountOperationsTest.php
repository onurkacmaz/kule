<?php

use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Features\Mcp\Operations\AccountOperations;
use Features\Mcp\Operations\RunCatalogTool;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Shared\Support\SubscriptionPaymentEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('maps account operations only to declared route parameters and allowed actions', function (): void {
    foreach (AccountOperations::all() as $name => $operation) {
        expect($operation['description'])->not->toBeEmpty();
        expect($operation['scope'])->toMatch('/^[a-z-]+\.(read|write)$/');
        expect(array_key_exists('organization_id', $operation['input']))->toBeFalse();

        if (isset($operation['handoff'])) {
            expect($operation['handoff'])->toMatch('#^/[a-z/-]+$#');
            expect($operation)->not->toHaveKey('route');

            continue;
        }

        $route = Route::getRoutes()->getByName($operation['route']);
        expect($route)->not->toBeNull($name);
        expect(array_keys($operation['params'] ?? []))->toEqualCanonicalizing($route->parameterNames(), $name);

        foreach ($operation['params'] ?? [] as $argument) {
            expect($argument === '@organization' || isset($operation['input'][$argument]))->toBeTrue($name);
        }
    }
});

it('routes payment and identity actions to Kule and scopes sensitive writes to approval', function (): void {
    $operations = AccountOperations::all();

    expect($operations['request_plan_change'])->toMatchArray([
        'handoff' => '/plans', 'approval' => true, 'role' => 'admin',
    ])->not->toHaveKey('route');
    expect($operations['request_subscription_cancellation'])->toMatchArray([
        'handoff' => '/settings/billing', 'approval' => true, 'role' => 'admin',
    ])->not->toHaveKey('route');
    expect($operations['manage_account_security'])->toHaveKey('handoff', '/settings/security');
    expect($operations['manage_account_privacy'])->toHaveKey('handoff', '/settings/privacy');

    foreach ([
        'delete_organization', 'add_member', 'update_member_role', 'remove_member', 'invite_member', 'cancel_invitation',
        'create_role', 'update_role', 'delete_role', 'attach_role_permission', 'detach_role_permission',
        'create_webhook', 'update_webhook_target', 'update_webhook_delivery', 'delete_webhook',
    ] as $name) {
        expect($operations[$name])->toHaveKey('approval', true);
    }

    expect($operations['update_profile']['input'])->toBe(['name' => 'string', 'locale' => 'string']);
    expect($operations['update_webhook']['input'])->not->toHaveKeys(['url', 'headers', 'secret', 'events', 'is_active']);
});

it('projects webhook, invitation and audit metadata without secrets or arbitrary payloads', function (): void {
    $operations = AccountOperations::all();

    foreach ($operations as $name => $operation) {
        $blockedFields = preg_grep(
            '/(?:^|\.)(?:changes|metadata|payload|url|headers|response_body|error_message|secret|token|current_password|ip_address|user_agent)(?:\.|$)/',
            $operation['output'],
        );

        expect($blockedFields)->toBeEmpty($name);
    }
});

it('calls plan and self-profile routes using the authorized MCP connection', function (): void {
    config(['billing.provider' => 'stripe']);
    [$actor, $organization] = userInOrganization('owner');
    [$other] = userInOrganization('member', $organization);
    $plan = Plan::factory()->create(['price' => 2900, 'features' => ['mcp-access']]);
    $organization->subscriptions()->create([
        'name' => 'default', 'plan_id' => $plan->id, 'stripe_id' => 'sub_mcp_account', 'stripe_status' => 'active',
    ]);
    app(SubscriptionPaymentEvidence::class)->record($organization, 'stripe', 'sub_mcp_account', 'in_mcp_account', 2900);
    $connection = McpConnection::query()->create([
        'organization_id' => $organization->id,
        'user_id' => $actor->id,
        'oauth_client_id' => 'mcp-account-client',
        'client_name' => 'MCP test',
        'permissions' => ['billing.read', 'account.read', 'account.write'],
    ]);
    $run = fn (string $name, array $args = []) => app(RunCatalogTool::class)(
        $actor, $connection->id, $name, AccountOperations::all()[$name], $args,
    );

    expect(array_column($run('get_available_plans')['data'], 'id'))->toContain($plan->id)
        ->and($run('get_plan', ['plan_id' => $plan->id])['data']['id'])->toBe($plan->id)
        ->and($run('get_current_user')['data']['id'])->toBe($actor->id);

    $email = $actor->email;
    $otherName = $other->name;
    $updated = $run('update_profile', [
        'name' => 'New display name', 'email' => 'changed@example.test',
        'user_id' => $other->id, 'idempotency_key' => (string) Str::uuid(),
    ]);

    expect($updated['data']['id'])->toBe($actor->id)
        ->and($actor->refresh()->name)->toBe('New display name')
        ->and($actor->email)->toBe($email)
        ->and($other->refresh()->name)->toBe($otherName);
});
