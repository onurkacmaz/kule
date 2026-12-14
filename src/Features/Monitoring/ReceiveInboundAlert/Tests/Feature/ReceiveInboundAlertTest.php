<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\DeliverAlertJob;
use Features\Monitoring\Shared\Enums\AlertKind;
use Features\Monitoring\Shared\Enums\CheckStatus;
use Features\Monitoring\Shared\Enums\IncidentStatus;
use Features\Monitoring\Shared\Enums\MonitorStatus;
use Features\Monitoring\Shared\Enums\MonitorType;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->freezeTime();

    [$this->owner, $this->organization] = MonitoringFixtures::organization('free');
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->create([
        'type' => MonitorType::INBOUND,
        'url' => null,
        'inbound_provider' => 'generic',
        'inbound_token' => str_repeat('a', 64),
        'failure_threshold' => 1,
    ]);
    $this->url = '/api/v1/inbound/'.$this->monitor->inbound_token;
});

it('opens an incident with the alert title and stores the detail as text', function (): void {
    $this->postJson($this->url, [
        'status' => 'firing',
        'title' => 'Deploy failed',
        'detail' => 'The <b>production</b> deploy failed.',
    ])->assertAccepted()->assertJsonPath('status', 'recorded');

    $incident = Incident::query()->withoutOrganization()->where('monitor_id', $this->monitor->id)->sole();

    expect($this->monitor->fresh()->status)->toBe(MonitorStatus::DOWN)
        ->and($incident->cause)->toBe('Deploy failed')
        ->and($incident->isOpen())->toBeTrue()
        ->and($this->monitor->checks()->withoutOrganization()->sole()->response_body)->toBe('The <b>production</b> deploy failed.');
});

it('resolves the incident when the alert clears', function (): void {
    $this->postJson($this->url, ['status' => 'firing', 'title' => 'Deploy failed'])->assertAccepted();

    $incident = Incident::query()->withoutOrganization()->where('monitor_id', $this->monitor->id)->sole();

    $this->postJson($this->url, ['status' => 'resolved', 'title' => 'Deploy failed'])
        ->assertAccepted()->assertJsonPath('status', 'recorded');

    expect($incident->fresh()->status)->toBe(IncidentStatus::RESOLVED)
        ->and($this->monitor->fresh()->status)->toBe(MonitorStatus::UP);
});

it('records every resolved alert as a successful check without an incident', function (): void {
    Queue::fake([DeliverAlertJob::class]);
    NotificationChannel::factory()->forOrganization($this->organization)->create();

    $this->postJson($this->url, ['status' => 'resolved', 'title' => 'Deploy succeeded'])
        ->assertAccepted()->assertJsonPath('status', 'recorded');
    $this->postJson($this->url, ['status' => 'resolved', 'title' => 'Deploy succeeded'])
        ->assertAccepted()->assertJsonPath('status', 'recorded');

    $monitor = $this->monitor->fresh();

    expect(Incident::query()->withoutOrganization()->count())->toBe(0)
        ->and($monitor->status)->toBe(MonitorStatus::UP)
        ->and($monitor->last_checked_at)->not->toBeNull()
        ->and($monitor->checks()->withoutOrganization()->where('status', CheckStatus::UP->value)->count())->toBe(2)
        ->and(Queue::pushed(DeliverAlertJob::class)->count())->toBe(0);
});

it('does not open a second incident or send a second alert for repeated firing alerts', function (): void {
    Queue::fake([DeliverAlertJob::class]);
    NotificationChannel::factory()->forOrganization($this->organization)->create();

    $this->postJson($this->url, ['status' => 'firing', 'title' => 'Deploy failed'])->assertAccepted();
    $this->postJson($this->url, ['status' => 'firing', 'title' => 'Deploy failed'])->assertAccepted();

    expect(Incident::query()->withoutOrganization()->where('monitor_id', $this->monitor->id)->count())->toBe(1)
        ->and(Queue::pushed(DeliverAlertJob::class)->count())->toBe(1);
});

it('sends the incident alert to a notification channel', function (): void {
    Queue::fake([DeliverAlertJob::class]);
    NotificationChannel::factory()->forOrganization($this->organization)->create();

    $this->postJson($this->url, ['status' => 'firing', 'title' => 'Deploy failed'])->assertAccepted();

    $jobs = Queue::pushed(DeliverAlertJob::class);

    expect($jobs->count())->toBe(1)
        ->and($jobs->first()->alert->kind)->toBe(AlertKind::MONITOR_DOWN)
        ->and($jobs->first()->alert->details)->toBe(['cause' => 'Deploy failed']);
});

it('rejects unknown tokens, other monitor types and inactive organizations', function (): void {
    $this->postJson('/api/v1/inbound/unknown-token')->assertNotFound();

    $http = Monitor::factory()->forOrganization($this->organization)->create(['inbound_token' => str_repeat('b', 64)]);
    $this->postJson('/api/v1/inbound/'.str_repeat('b', 64))->assertNotFound();

    $this->organization->forceFill(['is_active' => false])->save();
    $this->postJson($this->url)->assertNotFound();

    expect($http->fresh()->status)->toBe(MonitorStatus::PENDING);
});

it('ignores alerts of paused monitors', function (): void {
    $this->monitor->forceFill(['is_paused' => true])->save();

    $this->postJson($this->url, ['status' => 'firing', 'title' => 'Deploy failed'])
        ->assertAccepted()->assertJsonPath('status', 'paused');

    expect(Incident::query()->withoutOrganization()->count())->toBe(0)
        ->and($this->monitor->checks()->withoutOrganization()->count())->toBe(0);
});

it('only accepts alerts from allowed addresses', function (): void {
    $this->monitor->forceFill(['allowed_ips' => ['203.0.113.0/24']])->save();

    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
        ->postJson($this->url, ['status' => 'firing', 'title' => 'Deploy failed'])
        ->assertForbidden()->assertJsonPath('status', 'error');

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
        ->postJson($this->url, ['status' => 'firing', 'title' => 'Deploy failed'])
        ->assertAccepted();
});

it('rejects bodies larger than 256 KB before parsing them', function (): void {
    $this->call('POST', $this->url, [], [], [], ['CONTENT_TYPE' => 'application/json'], str_repeat('a', 262145))
        ->assertStatus(413);

    expect($this->monitor->checks()->withoutOrganization()->count())->toBe(0);
});

it('rejects a bad provider signature', function (): void {
    $this->monitor->forceFill([
        'inbound_provider' => 'sentry',
        'inbound_secret' => 'shared-secret',
    ])->save();

    $this->withHeader('Sentry-Hook-Signature', 'deadbeef')
        ->postJson($this->url, ['action' => 'critical', 'data' => ['description_title' => 'Boom']])
        ->assertUnauthorized()->assertJsonPath('status', 'error');

    expect($this->monitor->checks()->withoutOrganization()->count())->toBe(0);
});

it('accepts a correctly signed provider alert', function (): void {
    $this->monitor->forceFill([
        'inbound_provider' => 'sentry',
        'inbound_secret' => 'shared-secret',
    ])->save();

    $body = '{"action":"critical","data":{"description_title":"Too many errors"}}';

    $this->call('POST', $this->url, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_SENTRY_HOOK_SIGNATURE' => hash_hmac('sha256', $body, 'shared-secret'),
    ], $body)->assertAccepted();

    expect(Incident::query()->withoutOrganization()->where('monitor_id', $this->monitor->id)->sole()->cause)->toBe('Too many errors');
});

it('rejects payloads the adapter does not understand', function (): void {
    $this->postJson($this->url, ['status' => 'maybe', 'title' => 'Unknown'])
        ->assertUnprocessable()->assertJsonPath('status', 'error');

    expect($this->monitor->checks()->withoutOrganization()->count())->toBe(0);
});

it('throttles alerts per token', function (): void {
    foreach (range(1, 30) as $ignored) {
        $this->postJson($this->url, ['status' => 'resolved', 'title' => 'Ignored'])->assertAccepted();
    }

    $this->postJson($this->url, ['status' => 'resolved', 'title' => 'Ignored'])->assertTooManyRequests();
});
