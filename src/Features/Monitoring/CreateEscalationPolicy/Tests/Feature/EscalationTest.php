<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\EscalationPolicy;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;
use Features\Monitoring\Shared\Alerting\DeliverAlertJob;
use Features\Monitoring\Shared\Notifications\MonitorAlertNotification;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->freezeTime();
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->alice = MonitoringFixtures::member($this->organization);
    $this->bob = MonitoringFixtures::member($this->organization);
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('rotates on-call shifts', function (): void {
    $response = ($this->api)()->postJson('/api/v1/on-call-schedules', [
        'name' => 'Primary',
        'timezone' => 'Europe/Istanbul',
        'rotation' => 'weekly',
        'starts_at' => now()->subDays(8)->toIso8601String(),
        'participants' => [$this->alice->id, $this->bob->id],
    ])->assertCreated()
        ->assertJsonPath('data.participants.0.name', $this->alice->name)
        ->assertJsonPath('data.shifts.0.user_id', $this->bob->id)
        ->assertJsonPath('data.shifts.1.user_id', $this->alice->id)
        ->assertJsonCount(4, 'data.shifts');

    ($this->api)()->getJson('/api/v1/on-call-schedules')->assertJsonCount(1, 'data');
    ($this->api)()->putJson('/api/v1/on-call-schedules/'.$response->json('data.id'), ['rotation' => 'daily'])->assertOk()->assertJsonPath('data.rotation', 'daily');

    ($this->api)()->postJson('/api/v1/on-call-schedules', [
        'name' => 'Strangers', 'rotation' => 'daily', 'starts_at' => now()->toIso8601String(), 'participants' => [MonitoringFixtures::member(MonitoringFixtures::organization()[1])->id],
    ])->assertUnprocessable()->assertJsonValidationErrors('participants');
});

it('validates escalation policies', function (): void {
    ($this->api)()->postJson('/api/v1/escalation-policies', ['name' => 'Bad', 'steps' => [['delay_minutes' => 10, 'user_ids' => [$this->alice->id]], ['delay_minutes' => 5, 'user_ids' => [$this->bob->id]]]])
        ->assertUnprocessable()->assertJsonValidationErrors('steps.1.delay_minutes');
    ($this->api)()->postJson('/api/v1/escalation-policies', ['name' => 'Empty', 'steps' => [['delay_minutes' => 0]]])
        ->assertUnprocessable()->assertJsonValidationErrors('steps.0');
    ($this->api)(MonitoringFixtures::member($this->organization))->postJson('/api/v1/escalation-policies', [])->assertForbidden();
});

it('escalates unacknowledged incidents step by step', function (): void {
    Notification::fake();
    Queue::fake([DeliverAlertJob::class]);
    $channel = NotificationChannel::factory()->forOrganization($this->organization)->create(['events' => ['monitor.down']]);
    $schedule = OnCallSchedule::query()->create([
        'organization_id' => $this->organization->id, 'name' => 'Primary', 'rotation' => 'weekly',
        'starts_at' => now()->subDay(), 'participants' => [$this->bob->id],
    ]);

    $policyId = ($this->api)()->postJson('/api/v1/escalation-policies', [
        'name' => 'Production',
        'steps' => [
            ['delay_minutes' => 0, 'channel_ids' => [$channel->id]],
            ['delay_minutes' => 10, 'user_ids' => [$this->alice->id]],
            ['delay_minutes' => 30, 'schedule_ids' => [$schedule->id]],
        ],
    ])->assertCreated()->json('data.id');

    $monitor = Monitor::factory()->forOrganization($this->organization)->down()->create(['name' => 'API']);
    ($this->api)()->putJson("/api/v1/monitors/{$monitor->id}", ['escalation_policy_id' => $policyId])->assertOk()->assertJsonPath('data.escalation_policy_id', $policyId);
    $incident = Incident::factory()->forMonitor($monitor)->create(['started_at' => now(), 'cause' => 'Timeout']);

    $this->artisan('incidents:escalate')->expectsOutput('Notified 1 escalation step(s).');
    Queue::assertPushed(DeliverAlertJob::class, fn ($job) => $job->channelId === $channel->id && $job->alert->kind->value === 'incident.escalated');

    $this->travel(11)->minutes();
    $this->artisan('incidents:escalate')->expectsOutput('Notified 1 escalation step(s).');
    Notification::assertSentTo($this->alice, MonitorAlertNotification::class, fn ($notification, $channels, $notifiable) => $notification->toMail($notifiable)->subject === '[Escalated] API');
    Notification::assertNotSentTo($this->bob, MonitorAlertNotification::class);

    ($this->api)()->postJson("/api/v1/incidents/{$incident->id}/acknowledge")->assertOk();
    $this->travel(30)->minutes();
    $this->artisan('incidents:escalate')->expectsOutput('Notified 0 escalation step(s).');

    expect($incident->fresh()->escalation_step)->toBe(2);
    Notification::assertNotSentTo($this->bob, MonitorAlertNotification::class);
});

it('does not escalate the incident of a deleted monitor', function (): void {
    Notification::fake();
    Queue::fake([DeliverAlertJob::class]);
    $channel = NotificationChannel::factory()->forOrganization($this->organization)->create(['events' => ['monitor.down']]);
    $policyId = ($this->api)()->postJson('/api/v1/escalation-policies', [
        'name' => 'Production',
        'steps' => [['delay_minutes' => 0, 'channel_ids' => [$channel->id]]],
    ])->assertCreated()->json('data.id');
    $monitor = Monitor::factory()->forOrganization($this->organization)->down()->create(['escalation_policy_id' => $policyId]);
    Incident::factory()->forMonitor($monitor)->create(['started_at' => now(), 'cause' => 'Timeout']);

    // The monitor is gone but its incident was left open (as before incidents ended with their monitor).
    $monitor->delete();

    $this->artisan('incidents:escalate')->expectsOutput('Notified 0 escalation step(s).');
    Queue::assertNotPushed(DeliverAlertJob::class);
});

it('notifies whoever is on call', function (): void {
    Notification::fake();
    $schedule = OnCallSchedule::query()->create([
        'organization_id' => $this->organization->id, 'name' => 'Primary', 'rotation' => 'daily',
        'starts_at' => now()->subHours(25), 'participants' => [$this->alice->id, $this->bob->id],
    ]);
    $policy = EscalationPolicy::query()->create(['organization_id' => $this->organization->id, 'name' => 'P', 'steps' => [['delay_minutes' => 0, 'schedule_ids' => [$schedule->id]]]]);
    $monitor = Monitor::factory()->forOrganization($this->organization)->down()->create(['escalation_policy_id' => $policy->id]);
    Incident::factory()->forMonitor($monitor)->create(['started_at' => now()]);

    $this->artisan('incidents:escalate');

    Notification::assertSentTo($this->bob, MonitorAlertNotification::class);
    Notification::assertNotSentTo($this->alice, MonitorAlertNotification::class);
});

it('refuses policies of other organizations', function (): void {
    $foreign = EscalationPolicy::query()->create(['organization_id' => MonitoringFixtures::organization()[1]->id, 'name' => 'X', 'steps' => []]);
    $monitor = Monitor::factory()->forOrganization($this->organization)->create();

    ($this->api)()->putJson("/api/v1/monitors/{$monitor->id}", ['escalation_policy_id' => $foreign->id])->assertUnprocessable();
});

it('publishes postmortems of resolved incidents on status pages', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->up()->create();
    $incident = Incident::factory()->forMonitor($monitor)->create(['started_at' => now()->subHour()]);
    $page = StatusPage::factory()->forOrganization($this->organization)->create(['slug' => 'acme']);
    $page->monitors()->attach($monitor, ['sort_order' => 0]);

    ($this->api)()->putJson("/api/v1/incidents/{$incident->id}/postmortem", ['postmortem' => 'A bad deploy.', 'published' => true])->assertStatus(409);

    $incident->forceFill(['status' => 'resolved', 'resolved_at' => now()])->save();

    ($this->api)()->putJson("/api/v1/incidents/{$incident->id}/postmortem", ['postmortem' => 'A bad deploy.', 'published' => true])
        ->assertOk()
        ->assertJsonPath('data.postmortem', 'A bad deploy.')
        ->assertJsonPath('data.postmortem_published_at', fn ($value) => $value !== null);

    $this->getJson('/api/v1/public/status-pages/acme')->assertJsonPath('data.incidents.0.postmortem', 'A bad deploy.');

    ($this->api)()->putJson("/api/v1/incidents/{$incident->id}/postmortem", ['postmortem' => 'Draft', 'published' => false])->assertOk();
    $this->getJson('/api/v1/public/status-pages/acme')->assertJsonPath('data.incidents.0.postmortem', null);
});
