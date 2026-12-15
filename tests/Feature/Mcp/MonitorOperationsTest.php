<?php

use App\Models\Organization;
use Features\Mcp\Approvals\Application\OperationApprovals;
use Features\Mcp\Approvals\Infrastructure\McpApproval;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Features\Mcp\Operations\MonitorOperations;
use Features\Mcp\Operations\RunCatalogTool;
use Features\Monitoring\Infrastructure\Eloquent\Models\EscalationPolicy;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Enums\IncidentStatus;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Shared\Support\SubscriptionPaymentEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['billing.provider' => 'stripe', 'app.frontend_url' => 'https://kule.example']);
    [$this->actor, $this->organization] = userInOrganization('owner');

    $plan = Plan::factory()->create(['price' => 2900, 'features' => ['mcp-access']]);
    $this->organization->subscriptions()->create([
        'name' => 'default',
        'plan_id' => $plan->id,
        'stripe_id' => 'sub_monitor_operations_test',
        'stripe_status' => 'active',
    ]);
    app(SubscriptionPaymentEvidence::class)->record(
        $this->organization, 'stripe', 'sub_monitor_operations_test', 'inv_monitor_operations_test', 2900,
    );

    $this->connection = McpConnection::query()->create([
        'organization_id' => $this->organization->id,
        'user_id' => $this->actor->id,
        'oauth_client_id' => 'test-monitor-client',
        'client_name' => 'Monitor client',
        'permissions' => ['monitors.read', 'monitors.write', 'reports.read'],
    ]);

    $this->run = fn (string $name, array $arguments = []): array => app(RunCatalogTool::class)(
        $this->actor, $this->connection->id, $name, MonitorOperations::all()[$name], $arguments,
    );
});

it('restricts all routes to known authorized handlers and declares approval targets', function (): void {
    $descriptors = MonitorOperations::all();

    foreach ($descriptors as $operation) {
        expect($operation['input'])->not->toHaveKey('organization_id');

        if (isset($operation['route'])) {
            $route = Route::getRoutes()->getByName($operation['route']);
            expect($route)->not->toBeNull()
                ->and($route->gatherMiddleware())->toContain('auth:sanctum', 'tenant.required')
                ->and($route->parameterNames())->toEqualCanonicalizing(array_keys($operation['params'] ?? []));
        }
    }

    expect($descriptors['bulk_update_monitors'])->toHaveKeys(['approval', 'targets'])
        ->and($descriptors['bulk_update_monitors']['input']['monitor_ids'])->toBe('array!')
        ->and($descriptors['import_monitors']['defaults'])->toBe(['source' => 'csv'])
        ->and($descriptors['update_monitor']['input'])->not->toHaveKey('notification_channel_ids')
        ->and($descriptors['set_monitor_alert_routing']['approval'])->toBeTrue();
});

it('projects check metadata without error messages or raw response bodies', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();
    $check = MonitorCheck::factory()->forMonitor($monitor)->failed('contains-hidden-secret')->create([
        'response_body' => 'contains-hidden-secret',
        'response_headers' => ['Set-Cookie' => 'contains-hidden-secret'],
        'steps' => [['name' => 'contains-hidden-secret', 'status' => 'down']],
    ]);

    $result = ($this->run)('get_monitor_checks', ['monitor_id' => $monitor->id, 'status' => 'down']);

    expect($result['status'])->toBe('completed')
        ->and($result['data'][0]['id'])->toBe($check->id)
        ->and($result['data'][0]['has_screenshot'])->toBeFalse()
        ->and(json_encode($result))->not->toContain('contains-hidden-secret');

    expect(($this->run)('get_check_screenshot'))->toMatchArray([
        'status' => 'user_action_required', 'url' => 'https://kule.example/monitors',
    ]);
});

it('runs monitor mutations through their existing handlers and stages bulk work for approval', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->up()->create();
    $other = Monitor::factory()->create();

    expect(fn () => ($this->run)('pause_monitor', ['monitor_id' => $monitor->id]))
        ->toThrow(fn (HttpException $error) => expect($error->getStatusCode())->toBe(422));

    $key = (string) Str::uuid();
    $pause = ($this->run)('pause_monitor', ['monitor_id' => $monitor->id, 'idempotency_key' => $key]);

    expect($pause['data']['is_paused'])->toBeTrue()
        ->and($monitor->refresh()->is_paused)->toBeTrue();

    // A retry with the same key replays the stored result instead of running the change again.
    $monitor->forceFill(['is_paused' => false])->save();
    expect(($this->run)('pause_monitor', ['monitor_id' => $monitor->id, 'idempotency_key' => $key]))->toBe($pause)
        ->and($monitor->refresh()->is_paused)->toBeFalse();

    expect(fn () => ($this->run)('pause_monitor', ['monitor_id' => $other->id, 'idempotency_key' => $key]))
        ->toThrow(fn (HttpException $error) => expect($error->getStatusCode())->toBe(409));
    $monitor->forceFill(['is_paused' => true])->save();

    $approval = ($this->run)('bulk_update_monitors', ['action' => 'delete', 'monitor_ids' => [$monitor->id]]);

    expect($approval['status'])->toBe('pending_approval')
        ->and($monitor->fresh())->not->toBeNull();

    expect(fn () => ($this->run)('bulk_update_monitors', ['action' => 'delete', 'monitor_ids' => [$other->id]]))
        ->toThrow(fn (HttpException $error) => expect($error->getStatusCode())->toBe(404));
});

it('summarizes only active monitor health and surfaces presentation-safe report results', function (): void {
    $this->travelTo('2026-12-15 12:00:00');
    $healthy = Monitor::factory()->forOrganization($this->organization)->up()->create([
        'name' => 'Healthy',
        'created_at' => '2026-12-01',
    ]);
    $failing = Monitor::factory()->forOrganization($this->organization)->down()->create([
        'name' => 'Failing',
        'created_at' => '2026-12-01',
        'url' => 'https://example.com/health?token=private-token',
    ]);
    Monitor::factory()->forOrganization($this->organization)->up()->paused()->create(['created_at' => '2026-12-01']);
    Monitor::factory()->forOrganization(Organization::factory()->create())->down()->create(['created_at' => '2026-12-01']);
    MonitorCheck::factory()->forMonitor($healthy)->create(['checked_at' => '2026-12-14 12:00:00']);
    MonitorCheck::factory()->forMonitor($failing)->failed()->create(['checked_at' => '2026-12-14 12:00:00']);
    $this->artisan('monitors:rollup-checks')->assertSuccessful();

    expect(($this->run)('get_dashboard_overview')['data'])->toBe([
        'total' => 3, 'paused' => 1, 'pending' => 0, 'up' => 1, 'degraded' => 0, 'down' => 1,
    ]);

    $dates = ['from' => '2026-12-01', 'to' => '2026-12-14'];
    $comparison = ($this->run)('compare_periods', [...$dates, 'compare' => false, 'format' => 'csv']);
    $ranking = ($this->run)('get_worst_performing_monitors', [...$dates, 'per_page' => 1]);
    $trends = ($this->run)('get_performance_trends', [...$dates, 'page' => 2, 'per_page' => 1]);

    expect($comparison['data']['previous']['to'])->toBe('2026-11-30')
        ->and($ranking['data']['monitors'][0]['monitor_id'])->toBe($failing->id)
        ->and($ranking['data']['pagination'])->toBe(['page' => 1, 'per_page' => 1, 'total' => 2, 'next_page' => 2])
        ->and($trends['data']['daily'][0]['date'])->toBe('2026-12-02')
        ->and(json_encode([$comparison, $ranking, $trends]))->not->toContain('private-token');
});

it('summarizes incidents with causes, noisiest monitors and responders without internal ids', function (): void {
    $this->travelTo('2026-12-15 12:00:00');
    $monitor = Monitor::factory()->forOrganization($this->organization)->create([
        'name' => 'API',
        'created_at' => '2026-12-01',
    ]);
    MonitorCheck::factory()->forMonitor($monitor)->failed()->create(['checked_at' => '2026-12-14 12:00:00']);
    Incident::factory()->forMonitor($monitor)->create([
        'status' => IncidentStatus::RESOLVED,
        'cause' => 'Unexpected HTTP status 503.',
        'started_at' => '2026-12-14 10:00:00',
        'acknowledged_at' => '2026-12-14 10:02:00',
        'acknowledged_by' => $this->actor->id,
        'resolved_at' => '2026-12-14 10:10:00',
    ]);
    $this->artisan('monitors:rollup-checks')->assertSuccessful();

    $summary = ($this->run)('get_incident_summary', ['from' => '2026-12-01', 'to' => '2026-12-14']);

    expect($summary['status'])->toBe('completed')
        ->and($summary['data']['totals'])->toMatchArray([
            'incidents' => 1,
            'downtime_seconds' => 600,
            'mtta_seconds' => 120,
            'mttr_seconds' => 600,
            'acknowledged_percentage' => 100,
        ])
        ->and($summary['data']['causes'])->toBe([['category' => 'http_5xx', 'incidents' => 1]])
        ->and($summary['data']['noisiest'][0])->toMatchArray([
            'monitor_id' => $monitor->id,
            'name' => 'API',
            'incidents' => 1,
        ])
        ->and($summary['data']['responders'][0])->toMatchArray([
            'name' => $this->actor->name,
            'acknowledged' => 1,
            'after_hours' => 0,
        ])
        ->and($summary['data']['responders'][0])->not->toHaveKey('user_id')
        ->and($summary)->not->toHaveKey('monitors');
});

it('reports performance buckets with bounded per-region metrics', function (): void {
    $this->travelTo('2026-12-15 12:00:00');
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();
    MonitorCheck::factory()->forMonitor($monitor)->create(['region' => 'eu', 'response_time_ms' => 120, 'checked_at' => now()->subHour()]);
    MonitorCheck::factory()->forMonitor($monitor)->create(['region' => 'us', 'response_time_ms' => 340, 'checked_at' => now()->subHour()]);

    $result = ($this->run)('get_monitor_performance', ['monitor_id' => $monitor->id, 'period' => '24h']);

    expect($result['data']['regions'])->toBe(['eu', 'us'])
        ->and($result['data']['buckets'][22]['regions'][0])->toMatchArray(['region' => 'eu', 'p95' => 120])
        ->and($result['data']['buckets'][22]['regions'][1])->toMatchArray(['region' => 'us', 'p95' => 340]);
});

it('clears an escalation policy through an organization-aware approval link', function (): void {
    $policy = EscalationPolicy::query()->create([
        'organization_id' => $this->organization->id,
        'name' => 'On call',
        'steps' => [],
    ]);
    $monitor = Monitor::factory()->forOrganization($this->organization)->create([
        'escalation_policy_id' => $policy->id,
    ]);

    $request = ($this->run)('set_monitor_alert_routing', [
        'monitor_id' => $monitor->id, 'escalation_policy_id' => null,
    ]);
    expect($request['approval_url'])->toBe(
        'https://kule.example/settings/mcp/approvals/'.$request['operation_id'].'?organization='.$this->organization->id,
    )->and($monitor->refresh()->escalation_policy_id)->toBe($policy->id);

    $this->actingAs($this->actor, 'sanctum')
        ->withHeader('X-Organization-Id', $this->organization->id)
        ->postJson('/api/v1/mcp/approvals/'.$request['operation_id'].'/approve')
        ->assertOk()->assertJsonPath('data.status', 'completed');

    expect($monitor->refresh()->escalation_policy_id)->toBeNull();
});

it('links an export to the bound organization with the selected report filters', function (): void {
    $result = ($this->run)('export_report', [
        'format' => 'pdf', 'from' => '2026-12-01', 'to' => '2026-12-15', 'tag' => 'production&critical',
        'organization_id' => (string) Str::uuid(),
    ]);

    expect($result['data']['download_url'])->toBe(
        'https://kule.example/organizations/'.$this->organization->id.'/reports/export?format=pdf&from=2026-12-01&to=2026-12-15&tag=production%26critical',
    );
});

it('shows notification delivery targets without exposing provider credentials', function (): void {
    $approval = new McpApproval([
        'action' => 'create_notification_channel',
        'payload' => ['parameters' => [
            'type' => 'email',
            'config' => ['addresses' => ['ops@example.test'], 'auth_token' => 'secret-value'],
        ]],
    ]);
    $approvals = app(OperationApprovals::class);

    expect($approvals->preview($approval))->toBe(['type' => 'email', 'email_recipients' => 'ops@example.test']);

    $approval->payload = ['parameters' => [
        'type' => 'slack',
        'config' => ['webhook_url' => 'https://hooks.slack.com/services/T123/B456/private-token?secret=hidden'],
    ]];
    expect($approvals->preview($approval))->toBe(['type' => 'slack', 'webhook_host' => 'hooks.slack.com', 'webhook_destination_id' => 'T123 / B456']);
});
