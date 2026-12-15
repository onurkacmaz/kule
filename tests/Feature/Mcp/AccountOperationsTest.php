<?php

use Features\Mcp\Operations\AccountOperations;
use Illuminate\Support\Facades\Route;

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
