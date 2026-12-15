<?php

use Features\Mcp\Infrastructure\Eloquent\McpConnection;
use Features\Mcp\Servers\KuleServer;
use Features\Mcp\Tools\GetMonitorTool;
use Features\Mcp\Tools\GetReportOverviewTool;
use Features\Mcp\Tools\GetSlaReportTool;
use Features\Mcp\Tools\KuleReadTool;
use Features\Mcp\Tools\ListMonitorsTool;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Shared\Support\SubscriptionPaymentEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['billing.provider' => 'stripe']);
    [$this->actor, $this->organization] = userInOrganization();

    $plan = Plan::factory()->create(['price' => 2900, 'features' => ['mcp-access']]);
    $this->organization->subscriptions()->create([
        'name' => 'default',
        'plan_id' => $plan->id,
        'stripe_id' => 'sub_protocol_test',
        'stripe_status' => 'active',
    ]);
    app(SubscriptionPaymentEvidence::class)->record(
        $this->organization, 'stripe', 'sub_protocol_test', 'inv_protocol_test', 2900,
    );

    $this->connection = McpConnection::query()->create([
        'organization_id' => $this->organization->id,
        'user_id' => $this->actor->id,
        'oauth_client_id' => 'test-remote-client',
        'client_name' => 'Test MCP client',
        'permissions' => ['monitors.read', 'reports.read'],
    ]);

    request()->attributes->set(KuleReadTool::ACTOR_ATTRIBUTE, $this->actor);
    request()->attributes->set(KuleReadTool::CONNECTION_ATTRIBUTE, $this->connection->id);
});

it('advertises only permitted read tools and declares their input schemas', function () {
    KuleServer::tools()->assertRegistered([
        ListMonitorsTool::class, GetMonitorTool::class, GetReportOverviewTool::class, GetSlaReportTool::class,
    ]);

    $tool = app(GetMonitorTool::class)->toArray();

    expect($tool['name'])->toBe('get_monitor')
        ->and($tool['annotations']['readOnlyHint'])->toBeTrue()
        ->and($tool['annotations']['openWorldHint'])->toBeFalse()
        ->and($tool['inputSchema']['required'])->toBe(['monitor_id'])
        ->and($tool['inputSchema']['properties']['monitor_id']['format'])->toBe('uuid');

    $this->connection->update(['permissions' => ['reports.read']]);

    KuleServer::tools()->assertRegistered([GetReportOverviewTool::class, GetSlaReportTool::class])
        ->assertNotRegistered([ListMonitorsTool::class, GetMonitorTool::class]);

    KuleServer::tool(GetMonitorTool::class)->assertNotRegistered();
});

it('does not use a dashboard session or client arguments as trusted connection context', function () {
    request()->attributes->remove(KuleReadTool::ACTOR_ATTRIBUTE);
    request()->attributes->remove(KuleReadTool::CONNECTION_ATTRIBUTE);
    $this->actingAs($this->actor, 'sanctum');

    KuleServer::tools()->assertNotRegistered([
        ListMonitorsTool::class, GetMonitorTool::class, GetReportOverviewTool::class, GetSlaReportTool::class,
    ]);

    KuleServer::tool(ListMonitorsTool::class, [
        'kule_mcp_actor' => $this->actor->id,
        'kule_mcp_connection_id' => $this->connection->id,
    ])->assertNotRegistered();
});

it('serializes all four read tool results as structured content without monitor URLs', function () {
    $this->travelTo('2026-12-15 12:00:00');
    $monitor = Monitor::factory()->forOrganization($this->organization)->create([
        'name' => 'Production API',
        'created_at' => '2026-12-01',
        'url' => 'https://example.com/private?token=hidden-secret',
    ]);

    KuleServer::tool(ListMonitorsTool::class)
        ->assertOk()
        ->assertStructuredContentPath('data.monitors.0.id', $monitor->id)
        ->assertDontSee('hidden-secret');

    KuleServer::tool(GetMonitorTool::class, ['monitor_id' => $monitor->id])
        ->assertOk()
        ->assertStructuredContentPath('data.id', $monitor->id)
        ->assertStructuredContentPath('data.stats.last_24h.uptime_percentage', null)
        ->assertDontSee('hidden-secret');

    KuleServer::tool(GetReportOverviewTool::class, ['from' => '2026-12-01', 'to' => '2026-12-14'])
        ->assertOk()
        ->assertStructuredContentPath('data.monitors.0.monitor_id', $monitor->id)
        ->assertDontSee('hidden-secret');

    KuleServer::tool(GetSlaReportTool::class, ['month' => '2026-12'])
        ->assertOk()
        ->assertStructuredContentPath('data.monitors.0.monitor_id', $monitor->id)
        ->assertDontSee('hidden-secret');
});

it('returns structured tool errors for invalid arguments', function () {
    KuleServer::tool(GetMonitorTool::class, ['monitor_id' => 'not-a-uuid'])
        ->assertHasErrors()
        ->assertStructuredContentPath('error.code', 'validation_failed')
        ->assertStructuredContentPath('error.fields.0', 'monitor_id')
        ->assertDontSee('not-a-uuid');
});
