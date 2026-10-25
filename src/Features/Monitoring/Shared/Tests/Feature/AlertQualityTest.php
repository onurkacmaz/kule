<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\Alert;
use Features\Monitoring\Shared\Alerting\AlertDispatcher;
use Features\Monitoring\Shared\Alerting\AlertPresenter;
use Features\Monitoring\Shared\Alerting\DeliverAlertJob;
use Features\Monitoring\Shared\Enums\AlertKind;
use Features\Monitoring\Shared\Notifications\MonitorDownNotification;
use Features\Monitoring\Shared\Support\AcknowledgementLink;
use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\MonitorStatusRecorder;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Notification::fake();
    Queue::fake([DeliverAlertJob::class]);
    $this->travelTo(now()->startOfHour());
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->channel = NotificationChannel::factory()->forOrganization($this->organization)->create();
    $this->recorder = app(MonitorStatusRecorder::class);
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
    $this->kinds = fn () => Queue::pushed(DeliverAlertJob::class)->map(fn (DeliverAlertJob $job) => $job->alert->kind->value)->values()->all();
});

it('holds back the alerts of monitors whose parent is down', function (): void {
    $database = Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'Database', 'failure_threshold' => 1]);
    $api = Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'API', 'failure_threshold' => 1]);

    ($this->api)()->putJson("/api/v1/monitors/{$api->id}", ['parent_monitor_id' => $database->id])
        ->assertOk()->assertJsonPath('data.parent_monitor_id', $database->id);

    $this->recorder->record($database, CheckResult::down('Connection refused'));
    $this->recorder->record($api->fresh(), CheckResult::down('HTTP 502'));

    $incident = Incident::query()->withoutOrganization()->where('monitor_id', $api->id)->sole();
    expect($incident->suppressed_reason)->toBe('dependency')
        ->and($incident->suppressed_by_monitor_id)->toBe($database->id)
        ->and(($this->kinds)())->toBe(['monitor.down']);
    Notification::assertSentTimes(MonitorDownNotification::class, 1);

    // The API recovers with the database: nobody hears about it.
    $this->recorder->record($database->fresh(), CheckResult::up(200));
    $this->recorder->record($api->fresh(), CheckResult::up(200));
    expect(($this->kinds)())->toBe(['monitor.down', 'monitor.up']);
});

it('alerts outages that outlast the parent outage', function (): void {
    $database = Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'Database', 'failure_threshold' => 1]);
    $api = Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'API', 'failure_threshold' => 1, 'parent_monitor_id' => $database->id]);

    $this->recorder->record($database, CheckResult::down('Connection refused'));
    $this->recorder->record($api, CheckResult::down('HTTP 502'));
    $this->recorder->record($database->fresh(), CheckResult::up(200));

    $this->artisan('incidents:review-suppressed')->expectsOutput('Released 0 suppressed outage(s).');

    $this->travel(6)->minutes();
    $this->artisan('incidents:review-suppressed')->expectsOutput('Released 1 suppressed outage(s).');

    expect(Incident::query()->withoutOrganization()->where('monitor_id', $api->id)->sole()->suppressed_reason)->toBeNull()
        ->and(($this->kinds)())->toBe(['monitor.down', 'monitor.up', 'monitor.down']);
    Notification::assertSentTimes(MonitorDownNotification::class, 2);
});

it('refuses dependency loops', function (): void {
    $a = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'A']);
    $b = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'B', 'parent_monitor_id' => $a->id]);
    $foreign = Monitor::factory()->create();

    ($this->api)()->putJson("/api/v1/monitors/{$a->id}", ['parent_monitor_id' => $b->id])
        ->assertUnprocessable()->assertJsonValidationErrors(['parent_monitor_id' => 'This monitor already depends on B.']);
    ($this->api)()->putJson("/api/v1/monitors/{$a->id}", ['parent_monitor_id' => $a->id])
        ->assertUnprocessable()->assertJsonValidationErrors('parent_monitor_id');
    ($this->api)()->putJson("/api/v1/monitors/{$a->id}", ['parent_monitor_id' => $foreign->id])
        ->assertUnprocessable()->assertJsonValidationErrors('parent_monitor_id');
});

it('alerts once while a monitor flaps and again when it settles', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'Shop', 'failure_threshold' => 1]);

    foreach (range(1, 4) as $round) {
        $this->recorder->record($monitor->fresh(), CheckResult::down('Timeout'));
        $this->travel(2)->minutes();
        $this->recorder->record($monitor->fresh(), CheckResult::up(200));
        $this->travel(2)->minutes();
    }

    // Two outages alert normally, the third starts the flapping.
    expect(($this->kinds)())->toBe(['monitor.down', 'monitor.up', 'monitor.down', 'monitor.up', 'monitor.flapping'])
        ->and($monitor->fresh()->flapping_since)->not->toBeNull();

    $this->travel(31)->minutes();
    $this->artisan('incidents:review-suppressed');

    expect(($this->kinds)())->toBe(['monitor.down', 'monitor.up', 'monitor.down', 'monitor.up', 'monitor.flapping', 'monitor.stable'])
        ->and($monitor->fresh()->flapping_since)->toBeNull();
});

it('alerts the outage of a flapping monitor that stays down', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'Shop', 'failure_threshold' => 1]);

    foreach (range(1, 3) as $round) {
        $this->recorder->record($monitor->fresh(), CheckResult::down('Timeout'));
        $this->travel(1)->minute();
        if ($round < 3) {
            $this->recorder->record($monitor->fresh(), CheckResult::up(200));
            $this->travel(1)->minute();
        }
    }

    $this->travel(31)->minutes();
    $this->artisan('incidents:review-suppressed')->expectsOutput('Released 1 suppressed outage(s).');

    expect(array_slice(($this->kinds)(), -2))->toBe(['monitor.flapping', 'monitor.down'])
        ->and(Incident::query()->withoutOrganization()->where('monitor_id', $monitor->id)->where('status', 'open')->sole()->suppressed_reason)->toBeNull();
});

it('keeps quiet hours for everything but critical alerts', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Shop']);
    $this->channel->update(['quiet_hours' => ['start' => '22:00', 'end' => '08:00', 'timezone' => 'Europe/Istanbul']]);
    $dispatcher = app(AlertDispatcher::class);
    $send = fn (AlertKind $kind) => $dispatcher->send(Alert::forMonitor($kind, $monitor, null, 'now'), [$this->channel->fresh()]);

    $this->travelTo('2026-10-25 21:30:00 UTC'); // 00:30 in Istanbul
    $send(AlertKind::MONITOR_DEGRADED);
    $send(AlertKind::MONITOR_DOWN);
    $this->travelTo('2026-10-25 09:00:00 UTC'); // 12:00
    $send(AlertKind::MONITOR_DEGRADED);

    expect(($this->kinds)())->toBe(['monitor.down', 'monitor.degraded']);

    ($this->api)()->putJson("/api/v1/notification-channels/{$this->channel->id}", ['quiet_hours' => ['start' => '23:00', 'end' => '23:00']])
        ->assertUnprocessable()->assertJsonValidationErrors('quiet_hours.end');
    ($this->api)()->putJson("/api/v1/notification-channels/{$this->channel->id}", ['quiet_hours' => ['start' => '23:00', 'end' => '07:30']])
        ->assertOk()->assertJsonPath('data.quiet_hours', ['start' => '23:00', 'end' => '07:30', 'timezone' => 'UTC']);
});

it('acknowledges incidents from the link in alerts', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'Shop', 'failure_threshold' => 1]);
    $this->recorder->record($monitor, CheckResult::down('Timeout'));
    $incident = Incident::query()->withoutOrganization()->where('monitor_id', $monitor->id)->sole();
    $url = '/api/v1/public/incident-acknowledgements/'.AcknowledgementLink::token($incident->id);

    expect(app(AlertPresenter::class)->present(Queue::pushed(DeliverAlertJob::class)->first()->alert, 'en')->acknowledgeLink)
        ->toEndWith('/acknowledge/'.AcknowledgementLink::token($incident->id));

    $this->getJson($url)->assertOk()->assertJsonPath('data.monitor_name', 'Shop')->assertJsonPath('data.can_acknowledge', true);
    $this->postJson($url, ['name' => 'Ayşe'])->assertOk()
        ->assertJsonPath('data.can_acknowledge', false)
        ->assertJsonPath('data.acknowledgement_note', 'Acknowledged from an alert link by Ayşe.');

    expect($incident->fresh()->acknowledged_at)->not->toBeNull()->and($incident->fresh()->acknowledged_by)->toBeNull();

    $this->getJson('/api/v1/public/incident-acknowledgements/'.$incident->id.'.'.str_repeat('0', 40))->assertNotFound();
});
