<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config(['monitoring.ai.api_key' => 'test-key', 'monitoring.ai.daily_limit' => 20]);
    Cache::flush();
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->create();
    $this->incident = Incident::factory()->forMonitor($this->monitor)->create(['postmortem' => null]);
    $this->endpoint = fn (?Incident $incident = null) => '/api/v1/incidents/'.($incident ?? $this->incident)->id.'/postmortem/draft';
    $this->call = fn (?Incident $incident = null) => $this->actingAs($this->owner, 'sanctum')
        ->withHeader('X-Organization-Id', $this->organization->id)
        ->postJson(($this->endpoint)($incident));
});

function draftAnswer(): Illuminate\Http\Client\PromiseInterface|PromiseInterface
{
    return Http::response([
        'content' => [['type' => 'text', 'text' => '{"summary":"Short summary.","postmortem":"Full postmortem."}']],
        'stop_reason' => 'end_turn',
    ]);
}

it('returns a draft for a pro member and stores nothing', function (): void {
    Http::fake(['api.anthropic.com/*' => draftAnswer()]);
    ($this->call)()->assertOk()
        ->assertJsonPath('data.summary', 'Short summary.')
        ->assertJsonPath('data.postmortem', 'Full postmortem.');

    expect($this->incident->fresh()->postmortem)->toBeNull();
});

it('refuses organizations without the pro feature and makes no outbound call', function (): void {
    Http::fake();
    [$owner, $organization] = MonitoringFixtures::organization();
    $monitor = Monitor::factory()->forOrganization($organization)->create();
    $incident = Incident::factory()->forMonitor($monitor)->create();

    $this->actingAs($owner, 'sanctum')->withHeader('X-Organization-Id', $organization->id)
        ->postJson(($this->endpoint)($incident))->assertForbidden();

    Http::assertNothingSent();
});

it('is not available without an api key', function (): void {
    config(['monitoring.ai.api_key' => '']);
    Http::fake();

    ($this->call)()->assertNotFound();

    Http::assertNothingSent();
});

it('does not find the incident of another organization and keeps the quota', function (): void {
    [, $otherOrganization] = MonitoringFixtures::organization('pro-monthly');
    $otherMonitor = Monitor::factory()->forOrganization($otherOrganization)->create();
    $foreign = Incident::factory()->forMonitor($otherMonitor)->create();

    Http::fake();

    ($this->call)($foreign)->assertNotFound();

    Http::assertNothingSent();
    expect(Cache::get('monitoring:ai-incident-drafts:'.$this->organization->id.':'.now()->toDateString()))->toBeNull();
});

it('limits drafts per organization per day', function (): void {
    config(['monitoring.ai.daily_limit' => 2]);
    Http::fake(['api.anthropic.com/*' => draftAnswer()]);

    ($this->call)()->assertOk();
    ($this->call)()->assertOk();
    ($this->call)()->assertStatus(429);

    Http::assertSentCount(2);
});

it('does not count a failed provider call against the day', function (): void {
    config(['monitoring.ai.daily_limit' => 1]);
    Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'down'], 500)]);

    ($this->call)()->assertStatus(502);
    Http::swap(new Factory);
    Http::fake(['api.anthropic.com/*' => draftAnswer()]);
    ($this->call)()->assertOk();
});

it('answers 502 with a generic message when the provider fails', function (): void {
    Http::fake(['api.anthropic.com/*' => Http::response(['error' => 'secret provider detail'], 500)]);

    $response = ($this->call)()->assertStatus(502);

    expect($response->getContent())->not->toContain('secret provider detail');
});

it('answers 502 for an empty provider answer instead of an empty draft', function (): void {
    Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => '']], 'stop_reason' => 'end_turn'])]);

    ($this->call)()->assertStatus(502);
});

it('requires incident management permission', function (): void {
    Http::fake();
    $member = MonitoringFixtures::member($this->organization);

    $this->actingAs($member, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id)
        ->postJson(($this->endpoint)())->assertForbidden();
});
