<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    // Assertions compare timestamps computed by the code under test and by
    // the test itself: keep both on the same second.
    $this->freezeTime();

    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('resumes an http monitor and checks it right away', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->paused()->create(['next_check_at' => now()->addDay()]);

    ($this->api)()->postJson("/api/v1/monitors/{$monitor->id}/resume")
        ->assertOk()
        ->assertJsonPath('data.is_paused', false);

    expect($monitor->fresh()->next_check_at->lte(now()))->toBeTrue();
});

it('gives resumed heartbeat monitors a full interval', function (): void {
    // Heartbeat monitors are a Pro feature.
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $monitor = Monitor::factory()->forOrganization($this->organization)->heartbeat()->paused()->create(['interval_seconds' => 600]);

    ($this->api)()->postJson("/api/v1/monitors/{$monitor->id}/resume")->assertOk();

    expect($monitor->fresh()->next_check_at->timestamp)->toBe(now()->addSeconds(660)->timestamp);
});

it('leaves active monitors untouched', function (): void {
    $next = now()->addHour()->startOfSecond();
    $monitor = Monitor::factory()->forOrganization($this->organization)->create(['next_check_at' => $next]);

    ($this->api)()->postJson("/api/v1/monitors/{$monitor->id}/resume")->assertOk();

    expect($monitor->fresh()->next_check_at->equalTo($next))->toBeTrue();
});

it('requires the monitors.manage permission', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->paused()->create();

    ($this->api)(MonitoringFixtures::member($this->organization))
        ->postJson("/api/v1/monitors/{$monitor->id}/resume")
        ->assertForbidden();
});
