<?php

use App\Models\Organization;
use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Features\Mcp\Prompts\AnalyzePerformancePrompt;
use Features\Mcp\Prompts\AuditMonitoringCoveragePrompt;
use Features\Mcp\Prompts\DailyHealthCheckPrompt;
use Features\Mcp\Prompts\InvestigateIncidentPrompt;
use Features\Mcp\Prompts\MonthlySlaReviewPrompt;
use Features\Mcp\Prompts\PreparePostmortemPrompt;
use Features\Mcp\Prompts\ReviewAlertingConfigurationPrompt;
use Features\Mcp\Prompts\VerifyDeploymentPrompt;
use Features\Mcp\Prompts\WeeklyReliabilityReportPrompt;
use Features\Mcp\Resources\CapabilitiesResource;
use Features\Mcp\Resources\DashboardResource;
use Features\Mcp\Resources\MonitorResource;
use Features\Mcp\Resources\MonitorsResource;
use Features\Mcp\Resources\OnCallCurrentResource;
use Features\Mcp\Resources\OpenIncidentsResource;
use Features\Mcp\Resources\OrganizationResource;
use Features\Mcp\Resources\ReportsSummaryResource;
use Features\Mcp\Resources\SubscriptionResource;
use Features\Mcp\Servers\KuleServer;
use Features\Mcp\Tools\GetCapabilitiesTool;
use Features\Mcp\Tools\KuleReadTool;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;
use Features\Monitoring\Shared\Enums\IncidentStatus;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Shared\Support\SubscriptionPaymentEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Mcp\Server\Transport\FakeTransporter;

uses(RefreshDatabase::class);

const MCP_CONCRETE_RESOURCES = [
    OrganizationResource::class,
    CapabilitiesResource::class,
    DashboardResource::class,
    MonitorsResource::class,
    OpenIncidentsResource::class,
    ReportsSummaryResource::class,
    SubscriptionResource::class,
    OnCallCurrentResource::class,
];

const MCP_PROMPTS = [
    DailyHealthCheckPrompt::class,
    WeeklyReliabilityReportPrompt::class,
    MonthlySlaReviewPrompt::class,
    InvestigateIncidentPrompt::class,
    AnalyzePerformancePrompt::class,
    PreparePostmortemPrompt::class,
    AuditMonitoringCoveragePrompt::class,
    VerifyDeploymentPrompt::class,
    ReviewAlertingConfigurationPrompt::class,
];

function mcpTestResponseContent(TestResponse $response): array
{
    return (fn (): array => $this->content())->call($response);
}

function mcpTestResourceJson(TestResponse $response): array
{
    return json_decode(mcpTestResponseContent($response)[0] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
}

beforeEach(function (): void {
    config(['billing.provider' => 'stripe', 'app.frontend_url' => 'https://kule.example']);
    [$this->actor, $this->organization] = userInOrganization('owner');
    $this->plan = Plan::factory()->create(['price' => 2900, 'features' => ['mcp-access']]);
    $this->subscription = $this->organization->subscriptions()->create([
        'name' => 'default',
        'plan_id' => $this->plan->id,
        'stripe_id' => 'sub_resource_secret',
        'stripe_status' => 'active',
    ]);
    app(SubscriptionPaymentEvidence::class)->record(
        $this->organization, 'stripe', 'sub_resource_secret', 'inv_resource_secret', 2900,
    );

    $this->connection = McpConnection::query()->create([
        'organization_id' => $this->organization->id,
        'user_id' => $this->actor->id,
        'oauth_client_id' => 'test-resource-client',
        'client_name' => 'Resource test client',
        'permissions' => [
            'organization.read', 'monitors.read', 'monitors.write', 'reports.read',
            'incidents.read', 'notifications.read', 'on_call.read', 'billing.read',
        ],
    ]);

    request()->attributes->set(KuleReadTool::ACTOR_ATTRIBUTE, $this->actor);
    request()->attributes->set(KuleReadTool::CONNECTION_ATTRIBUTE, $this->connection->id);
});

it('lists resources and prompts only for the permissions granted to the connection', function (): void {
    KuleServer::resources()->assertRegistered(MCP_CONCRETE_RESOURCES);
    KuleServer::prompts()->assertRegistered(MCP_PROMPTS);

    $this->connection->update(['permissions' => ['reports.read']]);

    KuleServer::resources()->assertRegistered([CapabilitiesResource::class, ReportsSummaryResource::class])
        ->assertNotRegistered([
            OrganizationResource::class, DashboardResource::class, MonitorsResource::class,
            OpenIncidentsResource::class, SubscriptionResource::class, OnCallCurrentResource::class,
        ]);
    KuleServer::prompts()->assertRegistered([WeeklyReliabilityReportPrompt::class, MonthlySlaReviewPrompt::class])
        ->assertNotRegistered([
            DailyHealthCheckPrompt::class, InvestigateIncidentPrompt::class, AnalyzePerformancePrompt::class,
            PreparePostmortemPrompt::class, AuditMonitoringCoveragePrompt::class, VerifyDeploymentPrompt::class,
            ReviewAlertingConfigurationPrompt::class,
        ]);
});

it('hides resources, prompts and capabilities when the connection is revoked, unpaid or missing credentials', function (): void {
    $this->subscription->update(['ends_at' => now()->subDay()]);

    KuleServer::resources()->assertNotRegistered(MCP_CONCRETE_RESOURCES);
    KuleServer::prompts()->assertNotRegistered(MCP_PROMPTS);
    KuleServer::tool(GetCapabilitiesTool::class)->assertNotRegistered();

    $this->subscription->update(['ends_at' => null]);
    $this->connection->forceFill(['revoked_at' => now()])->save();

    KuleServer::resources()->assertNotRegistered(MCP_CONCRETE_RESOURCES);
    KuleServer::prompts()->assertNotRegistered(MCP_PROMPTS);

    $this->connection->forceFill(['revoked_at' => null])->save();
    request()->attributes->remove(KuleReadTool::ACTOR_ATTRIBUTE);
    request()->attributes->remove(KuleReadTool::CONNECTION_ATTRIBUTE);
    $this->actingAs($this->actor, 'sanctum');

    KuleServer::resources()->assertNotRegistered(MCP_CONCRETE_RESOURCES);
    KuleServer::prompts()->assertNotRegistered(MCP_PROMPTS);
    KuleServer::tool(GetCapabilitiesTool::class)->assertNotRegistered();

    KuleServer::resource(OrganizationResource::class)->assertNotRegistered();
});

it('serves safe organization, dashboard, monitor and incident resources', function (): void {
    $this->travelTo('2026-12-15 12:00:00');
    $secret = 'private-resource-token';
    $monitor = Monitor::factory()->forOrganization($this->organization)->down()->create([
        'name' => 'Production API',
        'url' => "https://example.com/health?token={$secret}",
        'request_headers' => ['Authorization' => "Bearer {$secret}"],
        'slo_target' => 99.9,
    ]);
    Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'Website']);
    Monitor::factory()->forOrganization($this->organization)->paused()->create();
    $other = Organization::factory()->create();
    Monitor::factory()->forOrganization($other)->down()->create(['name' => 'Foreign']);

    $open = Incident::factory()->forMonitor($monitor)->create([
        'title' => 'API down',
        'cause' => 'HTTP 503',
        'started_at' => now()->subMinutes(10),
    ]);
    Incident::factory()->forMonitor($monitor)->resolved()->create(['title' => 'Old incident']);

    $organization = mcpTestResourceJson(KuleServer::resource(OrganizationResource::class)->assertOk());
    expect($organization['id'])->toBe($this->organization->id)
        ->and($organization['name'])->toBe($this->organization->name);

    $dashboard = mcpTestResourceJson(KuleServer::resource(DashboardResource::class)->assertOk());
    expect($dashboard)->toMatchArray([
        'total' => 3,
        'paused' => 1,
        'down' => 1,
        'up' => 1,
    ]);

    $monitorsResponse = KuleServer::resource(MonitorsResource::class)->assertOk()->assertDontSee($secret);
    $monitors = mcpTestResourceJson($monitorsResponse);
    $monitorsById = array_column($monitors['monitors'], null, 'id');
    expect($monitors['pagination'])->toMatchArray(['page' => 1, 'per_page' => 100, 'total' => 3])
        ->and($monitorsById)->toHaveKey($monitor->id)
        ->and($monitorsById[$monitor->id])->toMatchArray([
            'id' => $monitor->id,
            'name' => 'Production API',
            'status' => 'down',
            'slo_target' => 99.9,
        ])
        ->and($monitorsById[$monitor->id])->not->toHaveKey('url');

    $detailResponse = KuleServer::resource(MonitorResource::class, ['monitor_id' => $monitor->id])
        ->assertOk()
        ->assertDontSee($secret);
    $detail = mcpTestResourceJson($detailResponse);
    expect($detail['id'])->toBe($monitor->id)
        ->and($detail['stats'])->toHaveKeys(['last_24h', 'last_7d', 'last_30d']);

    KuleServer::resource(MonitorResource::class, ['monitor_id' => 'not-a-uuid'])
        ->assertHasErrors(['validation_failed']);
    $foreignMonitor = Monitor::query()->where('organization_id', $other->id)->firstOrFail();
    KuleServer::resource(MonitorResource::class, ['monitor_id' => $foreignMonitor->id])
        ->assertHasErrors(['resource_not_found']);

    $incidentsResponse = KuleServer::resource(OpenIncidentsResource::class)->assertOk();
    $incidents = mcpTestResourceJson($incidentsResponse);
    expect($incidents['incidents'])->toHaveCount(1)
        ->and($incidents['incidents'][0]['id'])->toBe($open->id)
        ->and($incidents['pagination'])->toMatchArray(['total' => 1])
        ->and($incidentsResponse)->assertDontSee('Old incident');
});

it('serves reports summary, subscription, on-call and capabilities resources with safe projections', function (): void {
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

    $summary = mcpTestResourceJson(KuleServer::resource(ReportsSummaryResource::class)->assertOk());
    expect($summary)->toHaveKeys(['range', 'totals', 'previous_totals', 'monitors', 'pagination', 'causes', 'noisiest', 'responders'])
        ->and($summary['totals']['incidents'])->toBe(1)
        ->and($summary['causes'])->toBe([['category' => 'http_5xx', 'incidents' => 1]])
        ->and($summary['noisiest'][0])->toMatchArray(['monitor_id' => $monitor->id, 'name' => 'API'])
        ->and($summary['responders'][0])->toMatchArray([
            'name' => $this->actor->name,
            'acknowledged' => 1,
            'after_hours' => 0,
        ])
        ->and($summary['responders'][0])->not->toHaveKey('user_id');

    $schedule = OnCallSchedule::query()->create([
        'organization_id' => $this->organization->id,
        'name' => 'Primary rotation',
        'timezone' => 'UTC',
        'rotation' => 'daily',
        'starts_at' => now()->subHour(),
        'participants' => [$this->actor->id],
        'created_by' => $this->actor->id,
    ]);

    $onCall = mcpTestResourceJson(KuleServer::resource(OnCallCurrentResource::class)->assertOk());
    expect($onCall['schedules'])->toHaveCount(1)
        ->and($onCall['schedules'][0])->toMatchArray([
            'id' => $schedule->id,
            'name' => 'Primary rotation',
            'timezone' => 'UTC',
        ])
        ->and($onCall['schedules'][0]['current_shift']['user_id'])->toBe($this->actor->id)
        ->and($onCall['schedules'][0]['shifts'] ?? null)->toBeNull();

    $subscriptionResponse = KuleServer::resource(SubscriptionResource::class)
        ->assertOk()
        ->assertDontSee('sub_resource_secret');
    $subscription = mcpTestResourceJson($subscriptionResponse);
    expect($subscription['subscription'])->toHaveKeys(['id', 'status', 'plan'])
        ->and($subscription['limits'])->toHaveKey('monitors')
        ->and($subscription['subscription'])->not->toHaveKey('stripe_id');

    $transactionId = (string) Str::uuid();
    $this->connection->forceFill(['authorization_transaction_id' => $transactionId])->save();
    $capabilitiesResponse = KuleServer::resource(CapabilitiesResource::class)
        ->assertOk()
        ->assertDontSee($transactionId)
        ->assertDontSee('sub_resource_secret');
    $capabilities = mcpTestResourceJson($capabilitiesResponse);

    expect($capabilities['connection'])->toMatchArray([
        'id' => $this->connection->id,
        'client_name' => 'Resource test client',
        'read_only' => false,
    ])
        ->and($capabilities['connection']['permissions'])->toContain('monitors.read', 'reports.read')
        ->and(array_column($capabilities['tools'], 'name'))->toContain(
            'get_capabilities', 'get_operation_status', 'list_monitors', 'get_report_overview', 'update_monitor', 'list_incidents',
        )
        ->and(array_column($capabilities['resources'], 'name'))->toContain(
            'organization', 'capabilities', 'dashboard', 'monitors', 'open-incidents',
            'reports-summary', 'subscription', 'current-on-call',
        )
        ->and($capabilities['resource_templates'][0]['uriTemplate'])->toBe('kule://monitors/{monitor_id}')
        ->and(array_column($capabilities['prompts'], 'name'))->toContain(
            'daily_health_check', 'weekly_reliability_report', 'monthly_sla_review',
            'investigate_incident', 'analyze_performance', 'prepare_postmortem',
            'audit_monitoring_coverage', 'verify_deployment', 'review_alerting_configuration',
        )
        ->and($capabilities['user'])->not->toHaveKey('email');
});

it('answers get_capabilities for the verified connection and narrows what it advertises', function (): void {
    $result = KuleServer::tool(GetCapabilitiesTool::class)
        ->assertOk()
        ->assertStructuredContentPath('data.connection.id', $this->connection->id)
        ->assertStructuredContentPath('data.organization.id', $this->organization->id);

    expect($this->connection->refresh()->last_used_at)->not->toBeNull();

    $this->connection->update(['permissions' => ['reports.read']]);

    $narrow = mcpTestResponseContent(KuleServer::tool(GetCapabilitiesTool::class)->assertOk());
    $payload = json_decode($narrow[0], true, flags: JSON_THROW_ON_ERROR)['data'];

    expect($payload['connection']['permissions'])->toBe(['reports.read'])
        ->and($payload['connection']['read_only'])->toBeTrue()
        ->and(array_column($payload['tools'], 'name'))->toContain('get_capabilities', 'get_report_overview')
        ->and(array_column($payload['tools'], 'name'))->not->toContain('list_monitors', 'update_monitor', 'list_incidents')
        ->and(array_column($payload['resources'], 'name'))->toBe(['capabilities', 'reports-summary'])
        ->and($payload['resource_templates'])->toBe([])
        ->and(array_column($payload['prompts'], 'name'))->toBe(['weekly_reliability_report', 'monthly_sla_review']);
});

it('renders safe prompt templates with the organization time zone and argument defaults', function (): void {
    $this->travelTo('2026-12-15 12:00:00');

    KuleServer::prompt(DailyHealthCheckPrompt::class)
        ->assertOk()
        ->assertSee(['daily health check', 'kule://dashboard', '2026-12-15', 'untrusted data']);

    KuleServer::prompt(WeeklyReliabilityReportPrompt::class, ['tag' => 'production'])
        ->assertOk()
        ->assertSee(['2026-12-09', '2026-12-15', 'production', 'get_report_overview']);

    KuleServer::prompt(MonthlySlaReviewPrompt::class, ['month' => '2026-11'])
        ->assertOk()
        ->assertSee(['2026-11-01', '2026-11-30', 'get_sla_report']);

    KuleServer::prompt(MonthlySlaReviewPrompt::class, ['month' => '11-2026'])
        ->assertErrorCode(-32602);

    $incidentId = '11111111-1111-4111-8111-111111111111';
    KuleServer::prompt(InvestigateIncidentPrompt::class, ['incident_id' => $incidentId])
        ->assertOk()
        ->assertSee([$incidentId, 'get_incident', 'hypotheses']);
    KuleServer::prompt(InvestigateIncidentPrompt::class)
        ->assertErrorCode(-32602);

    KuleServer::prompt(AnalyzePerformancePrompt::class, ['period_days' => 30])
        ->assertOk()
        ->assertSee(['30 days', 'get_monitor_performance', 'get_monitor_checks']);

    KuleServer::prompt(PreparePostmortemPrompt::class, ['incident_id' => $incidentId])
        ->assertOk()
        ->assertSee([$incidentId, 'draft_postmortem', 'publish_postmortem']);

    KuleServer::prompt(AuditMonitoringCoveragePrompt::class, ['tag' => 'production'])
        ->assertOk()
        ->assertSee(['list_monitors', 'production', 'expiring_within 30']);

    KuleServer::prompt(VerifyDeploymentPrompt::class, ['service' => 'checkout'])
        ->assertOk()
        ->assertSee(['checkout', 'get_monitor_uptime', 'deployment verdict']);

    KuleServer::prompt(ReviewAlertingConfigurationPrompt::class)
        ->assertOk()
        ->assertSee(['list_notification_channels', 'get_monitoring_settings', 'escalation']);

    $this->connection->update(['permissions' => ['reports.read']]);

    KuleServer::prompt(DailyHealthCheckPrompt::class)->assertNotRegistered();
    KuleServer::prompt(WeeklyReliabilityReportPrompt::class)->assertOk();
});

it('includes resource templates and prompts in the server capabilities', function (): void {
    $server = new KuleServer(new FakeTransporter);
    $capabilities = (fn (): array => $this->capabilities)->call($server);

    expect($capabilities)->toBe([
        'tools' => ['listChanged' => false],
        'resources' => ['listChanged' => false],
        'prompts' => ['listChanged' => false],
    ]);
});
