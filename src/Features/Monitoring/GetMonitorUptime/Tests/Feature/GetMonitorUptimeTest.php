<?php

use App\Models\OrganizationSetting;
use Carbon\Carbon;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->create();
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('returns daily uptime in the organization timezone', function (): void {
    // 2026-10-20 01:30 in Istanbul (UTC+3) is 2026-10-19 22:30 UTC.
    $this->travelTo(Carbon::parse('2026-10-20 12:00:00', 'UTC'));

    OrganizationSetting::factory()->create(['organization_id' => $this->organization->id, 'timezone' => 'Europe/Istanbul', 'feature_flags' => null]);

    MonitorCheck::factory()->forMonitor($this->monitor)->create(['checked_at' => Carbon::parse('2026-10-19 22:30:00', 'UTC')]);
    MonitorCheck::factory()->forMonitor($this->monitor)->failed()->create(['checked_at' => Carbon::parse('2026-10-20 09:00:00', 'UTC')]);
    MonitorCheck::factory()->forMonitor($this->monitor)->create(['checked_at' => Carbon::parse('2026-10-19 12:00:00', 'UTC')]);

    $response = ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}/uptime?days=2")
        ->assertOk()
        ->assertJsonPath('data.timezone', 'Europe/Istanbul')
        ->assertJsonPath('data.checks', 3)
        ->assertJsonPath('data.failed', 1)
        ->assertJsonCount(2, 'data.days');

    expect($response->json('data.uptime_percentage'))->toEqual(66.667)
        ->and($response->json('data.days.0'))->toMatchArray(['date' => '2026-10-19', 'checks' => 1, 'failed' => 0])
        ->and($response->json('data.days.1'))->toMatchArray(['date' => '2026-10-20', 'checks' => 2, 'failed' => 1, 'uptime_percentage' => 50]);
});

it('defaults to 30 days in UTC', function (): void {
    ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}/uptime")
        ->assertOk()
        ->assertJsonPath('data.timezone', 'UTC')
        ->assertJsonPath('data.uptime_percentage', null)
        ->assertJsonCount(30, 'data.days');
});

it('validates the number of days', function (): void {
    ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}/uptime?days=365")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('days');
});

it('does not reveal monitors of other organizations', function (): void {
    ($this->api)()->getJson('/api/v1/monitors/'.Monitor::factory()->create()->id.'/uptime')->assertNotFound();
});
