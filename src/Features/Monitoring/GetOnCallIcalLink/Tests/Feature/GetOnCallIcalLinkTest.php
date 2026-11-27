<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->member = MonitoringFixtures::member($this->organization);
    $this->schedule = OnCallSchedule::query()->create([
        'organization_id' => $this->organization->id,
        'name' => 'Primary',
        'rotation' => 'daily',
        'starts_at' => now(),
        'participants' => [$this->member->id],
    ]);
    $this->endpoint = "/api/v1/on-call-schedules/{$this->schedule->id}/ical-token";
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
    config(['app.frontend_url' => 'https://app.example.com']);
});

test('a schedule without a link returns null and does not create one', function (): void {
    ($this->api)()->getJson($this->endpoint)->assertOk()->assertJsonPath('data.url', null);

    expect($this->schedule->fresh()->ical_token)->toBeNull();
});

test('the existing link is returned as is, without rotating the token', function (): void {
    $token = $this->schedule->icalToken();

    ($this->api)()->getJson($this->endpoint)
        ->assertOk()
        ->assertJsonPath('data.url', "https://app.example.com/api/backend/public/on-call-schedules/{$token}/calendar.ics");

    expect($this->schedule->fresh()->ical_token)->toBe($token);
});

test('members without alerting management cannot read the link', function (): void {
    $this->schedule->icalToken();

    $this->actingAs($this->member, 'sanctum')
        ->withHeader('X-Organization-Id', $this->organization->id)
        ->getJson($this->endpoint)
        ->assertForbidden();
});

test('a schedule of another organization is not found', function (): void {
    [$otherOwner, $otherOrganization] = MonitoringFixtures::organization();

    $this->actingAs($otherOwner, 'sanctum')
        ->withHeader('X-Organization-Id', $otherOrganization->id)
        ->getJson($this->endpoint)
        ->assertNotFound();
});
