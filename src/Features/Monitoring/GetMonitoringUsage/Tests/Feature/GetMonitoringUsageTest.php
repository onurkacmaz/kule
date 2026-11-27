<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\Subscription\Shared\Support\UsageTracker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('reports usage against the plan limits', function (): void {
    config(['monitoring.ping_binary' => 'kule-missing-ping', 'monitoring.ping_sockets' => false]);
    [$owner, $organization] = MonitoringFixtures::organization('free');
    Monitor::factory()->count(2)->forOrganization($organization)->create();
    (new UsageTracker($organization))->track('checks', 42);

    $this->actingAs($owner, 'sanctum')->withHeader('X-Organization-Id', $organization->id)
        ->getJson('/api/v1/monitoring/usage')
        ->assertOk()
        ->assertJsonPath('data.monitors', ['current' => 2, 'limit' => 3, 'remaining' => 1])
        ->assertJsonPath('data.checks_this_month', 42)
        ->assertJsonPath('data.min_interval_seconds', 300)
        ->assertJsonPath('data.check_retention_days', 7)
        ->assertJsonPath('data.available_types', ['http', 'tcp', 'dns', 'smtp', 'udp', 'grpc', 'inbound'])
        ->assertJsonPath('data.browser_available', false)
        ->assertJsonPath('data.notification_channels', ['current' => 0, 'limit' => 3, 'remaining' => 3])
        ->assertJsonPath('data.browser_monitors', ['current' => 0, 'limit' => 0, 'remaining' => 0])
        ->assertJsonPath('data.features', ['heartbeat_monitors' => false, 'browser_checks' => false, 'multi_step_checks' => false, 'status_page_branding' => false, 'status_page_custom_domain' => false, 'advanced_alert_channels' => false, 'status_page_subscribers' => false, 'status_page_private' => false, 'ai_incident_summary' => false]);
});

it('reports pro plan features and unlimited limits', function (): void {
    [$owner, $organization] = MonitoringFixtures::organization('pro-monthly');
    $plan = $organization->activeSubscription()->plan;
    $plan->forceFill(['limits' => [...$plan->limits, 'monitors' => -1]])->save();

    $this->actingAs($owner, 'sanctum')->withHeader('X-Organization-Id', $organization->id)
        ->getJson('/api/v1/monitoring/usage')
        ->assertOk()
        ->assertJsonPath('data.monitors', ['current' => 0, 'limit' => -1, 'remaining' => -1])
        ->assertJsonPath('data.min_interval_seconds', 30)
        ->assertJsonPath('data.available_types.0', 'http')
        ->assertJsonPath('data.available_types.1', 'api_flow')
        ->assertJsonPath('data.available_types.2', 'heartbeat')
        ->assertJsonPath('data.features', ['heartbeat_monitors' => true, 'browser_checks' => true, 'multi_step_checks' => true, 'status_page_branding' => true, 'status_page_custom_domain' => true, 'advanced_alert_channels' => true, 'status_page_subscribers' => true, 'status_page_private' => true, 'ai_incident_summary' => true]);
});
