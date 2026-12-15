<?php

use Features\Mcp\Operations\AlertingOperations;
use Features\Mcp\Operations\IncidentStatusOperations;
use Features\Mcp\Operations\ProjectOperationOutput;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

uses(TestCase::class);

it('maps incident, maintenance, status page, and alerting tools to tenant-protected API routes', function (): void {
    foreach ([...IncidentStatusOperations::all(), ...AlertingOperations::all()] as $operation) {
        if (isset($operation['handoff'])) {
            expect($operation['handoff'])->toBeIn(['/status-pages', '/settings/on-call', '/settings/notifications']);

            continue;
        }

        $route = Route::getRoutes()->getByName($operation['route']);

        expect($route)->not->toBeNull()
            ->and($route->gatherMiddleware())->toContain('auth:sanctum', 'tenant.required')
            ->and($route->parameterNames())->toBe(array_keys($operation['params'] ?? []));

        foreach ($operation['params'] ?? [] as $argument) {
            expect($operation['input'][$argument])->toBe('uuid!');
        }

        if (isset($operation['permission'])) {
            expect($route->gatherMiddleware())->toContain('tenant.permission:'.$operation['permission']);
        }

        if (isset($operation['role'])) {
            expect($route->gatherMiddleware())->toContain('tenant.role:'.$operation['role']);
        }
    }
});

it('requires approval for alert dispatch and changes to recipients', function (): void {
    $operations = AlertingOperations::all();
    foreach ([
        'create_notification_channel', 'update_notification_channel', 'test_notification_channel',
        'delete_notification_channel', 'create_on_call_schedule', 'update_on_call_schedule',
        'delete_on_call_schedule', 'create_on_call_override', 'delete_on_call_override',
        'create_escalation_policy', 'update_escalation_policy', 'delete_escalation_policy',
    ] as $name) {
        expect($operations[$name]['approval'])->toBeTrue();
    }

    expect($operations['manage_on_call_calendar']['handoff'])->toBe('/settings/on-call')
        ->and($operations['manage_device_push']['handoff'])->toBe('/settings/notifications')
        ->and($operations['update_monitoring_settings']['role'])->toBe('admin');
});

it('omits all provider credentials and delivery errors from alerting output', function (): void {
    $data = ['data' => [
        'id' => 'channel',
        'name' => 'Slack',
        'config' => ['webhook_url' => 'https://hooks.example.com/secret'],
        'last_delivery' => [
            'status' => 'failed',
            'error' => 'Missing token secret',
        ],
    ]];
    $operations = AlertingOperations::all();
    $project = new ProjectOperationOutput;

    expect($project($data, $operations['get_notification_channel']['output']))
        ->toBe(['data' => ['id' => 'channel', 'name' => 'Slack', 'last_delivery' => ['status' => 'failed']]]);
});

it('requires approval for deletes and public content and binds existing targets', function (): void {
    $operations = IncidentStatusOperations::all();

    foreach ([
        'rename_incident', 'reset_incident_title', 'post_incident_update', 'edit_incident_update',
        'delete_incident_update', 'publish_postmortem', 'save_unpublished_postmortem', 'delete_postmortem',
        'update_maintenance_window', 'delete_maintenance_window', 'update_status_page', 'delete_status_page',
        'set_status_page_domain', 'verify_status_page_domain', 'remove_status_page_domain', 'delete_status_page_subscriber',
    ] as $name) {
        expect($operations[$name]['approval'])->toBeTrue()
            ->and($operations[$name]['targets'])->not->toBeEmpty();
    }

    expect($operations['create_status_page']['approval'])->toBeTrue()
        ->and($operations['create_maintenance_window']['approval'])->toBeTrue()
        ->and($operations['publish_postmortem']['defaults'])->toBe(['published' => true])
        ->and($operations['save_unpublished_postmortem']['defaults'])->toBe(['published' => false]);
});

it('projects timeline content while keeping probe details and subscriber contact information out of MCP', function (): void {
    $operations = IncidentStatusOperations::all();
    $project = new ProjectOperationOutput;

    $incident = $project(['data' => [
        'id' => 'incident',
        'cause' => 'https://example.com/path?api_key=secret',
        'monitor' => ['name' => 'API', 'url' => 'https://example.com/path?api_key=secret'],
        'updates' => [['id' => 'update', 'message' => 'Investigating']],
    ]], $operations['get_incident']['output']);

    expect($incident)->toBe(['data' => [
        'id' => 'incident',
        'monitor' => ['name' => 'API'],
        'updates' => [['id' => 'update', 'message' => 'Investigating']],
    ]]);

    $subscribers = $project(['data' => [
        ['id' => 'subscriber', 'channel' => 'email', 'email' => 'private@example.com', 'token' => 'private-secret'],
    ]], $operations['list_status_page_subscribers']['output']);

    expect($subscribers)->toBe(['data' => [['id' => 'subscriber', 'channel' => 'email']]]);
});
