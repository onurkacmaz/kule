<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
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

    // Temporary route name until the public feed slice registers its route.
    Route::get('api/v1/public/on-call-schedules/{token}/calendar.ics', fn () => response(''))
        ->name('api.v1.public.on-call-schedules.ical');
    Route::getRoutes()->refreshNameLookups();
});

test('without a frontend url the link points at the api route', function (): void {
    config(['app.frontend_url' => null]);

    ($this->api)()->postJson($this->endpoint)
        ->assertOk()
        ->assertJsonPath('data.url', route('api.v1.public.on-call-schedules.ical', $this->schedule->fresh()->ical_token));

    expect($this->schedule->fresh()->ical_token)->toHaveLength(64)
        ->and($this->schedule->fresh()->ical_token)->not->toBeNull();
});

test('the link people copy is on the public frontend, not the address the api was reached on', function (): void {
    // Behind the frontend proxy the API is reached on an internal host, which no calendar app can open.
    config(['app.frontend_url' => 'https://app.example.com/']);

    $response = ($this->api)()->withServerVariables(['HTTP_HOST' => 'api.internal:8081'])->postJson($this->endpoint)->assertOk();
    $token = $this->schedule->fresh()->ical_token;

    $response->assertJsonPath('data.url', "https://app.example.com/api/backend/public/on-call-schedules/{$token}/calendar.ics");
    expect($response->json('data.url'))->not->toContain('api.internal');
});

test('rotating changes the token', function (): void {
    $first = ($this->api)()->postJson($this->endpoint)->assertOk()->json('data.url');
    $firstToken = $this->schedule->fresh()->ical_token;

    $second = ($this->api)()->postJson($this->endpoint)->assertOk()->json('data.url');
    $secondToken = $this->schedule->fresh()->ical_token;

    expect($secondToken)->toHaveLength(64)
        ->and($secondToken)->not->toBe($firstToken)
        ->and($second)->not->toBe($first)
        ->and($second)->toContain($secondToken);
});

test('other organization gets 404', function (): void {
    [$stranger, $other] = MonitoringFixtures::organization();
    $foreign = OnCallSchedule::query()->create([
        'organization_id' => $other->id,
        'name' => 'Theirs',
        'rotation' => 'daily',
        'starts_at' => now(),
        'participants' => [$stranger->id],
    ]);

    ($this->api)()->postJson("/api/v1/on-call-schedules/{$foreign->id}/ical-token")->assertNotFound();
});
