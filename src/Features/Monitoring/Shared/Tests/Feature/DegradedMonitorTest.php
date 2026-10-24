<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\DeliverAlertJob;
use Features\Monitoring\Shared\Enums\MonitorStatus;
use Features\Monitoring\Shared\Events\MonitorDegraded;
use Features\Monitoring\Shared\Events\MonitorPerformanceRecovered;
use Features\Monitoring\Shared\Notifications\MonitorAlertNotification;
use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\MonitorStatusRecorder;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->up()->create([
        'name' => 'API', 'failure_threshold' => 2, 'degraded_threshold_ms' => 1000,
    ]);
    $this->record = fn (CheckResult $result) => app(MonitorStatusRecorder::class)->record($this->monitor, $result);
});

it('becomes degraded after consecutive slow checks and up after a fast one', function (): void {
    Event::fake([MonitorDegraded::class, MonitorPerformanceRecovered::class]);

    ($this->record)(CheckResult::up(200, 1500));
    expect($this->monitor->fresh()->status)->toBe(MonitorStatus::UP);

    ($this->record)(CheckResult::up(200, 1800));
    expect($this->monitor->fresh())->status->toBe(MonitorStatus::DEGRADED)->consecutive_slow_checks->toBe(2);
    Event::assertDispatched(MonitorDegraded::class, fn ($event) => $event->responseTimeMs === 1800);

    ($this->record)(CheckResult::up(200, 2000));
    Event::assertDispatchedTimes(MonitorDegraded::class, 1);

    ($this->record)(CheckResult::up(200, 300));
    expect($this->monitor->fresh()->status)->toBe(MonitorStatus::UP);
    Event::assertDispatched(MonitorPerformanceRecovered::class, fn ($event) => $event->responseTimeMs === 300);
});

it('goes down from degraded and counts slow checks as up', function (): void {
    $this->monitor->forceFill(['status' => MonitorStatus::DEGRADED])->save();

    ($this->record)(CheckResult::down('Timeout'));
    ($this->record)(CheckResult::down('Timeout'));
    expect($this->monitor->fresh()->status)->toBe(MonitorStatus::DOWN);

    ($this->record)(CheckResult::up(200, 5000));
    expect($this->monitor->fresh()->status)->toBe(MonitorStatus::UP);
});

it('ignores speed without a threshold', function (): void {
    $this->monitor->forceFill(['degraded_threshold_ms' => null])->save();

    ($this->record)(CheckResult::up(200, 9000));
    ($this->record)(CheckResult::up(200, 9000));

    expect($this->monitor->fresh()->status)->toBe(MonitorStatus::UP);
});

it('alerts the team and the channels', function (): void {
    Notification::fake();
    Queue::fake([DeliverAlertJob::class]);
    NotificationChannel::factory()->forOrganization($this->organization)->create();

    ($this->record)(CheckResult::up(200, 1500));
    ($this->record)(CheckResult::up(200, 1500));
    ($this->record)(CheckResult::up(200, 200));

    Notification::assertSentTo($this->owner, MonitorAlertNotification::class, fn ($notification, $channels, $notifiable) => $notification->toMail($notifiable)->subject === '[Slow] API'
        && in_array('Response time: 1500 ms', $notification->toMail($notifiable)->introLines, true));
    expect(Queue::pushed(DeliverAlertJob::class)->map(fn ($job) => $job->alert->kind->value)->all())
        ->toBe(['monitor.degraded', 'monitor.performance_restored']);
});

it('shows degraded monitors on status pages', function (): void {
    $page = StatusPage::factory()->forOrganization($this->organization)->create(['slug' => 'acme']);
    $page->monitors()->attach($this->monitor, ['sort_order' => 0]);
    $this->monitor->forceFill(['status' => MonitorStatus::DEGRADED])->save();

    $this->getJson('/api/v1/public/status-pages/acme')
        ->assertJsonPath('data.status', 'degraded_performance')
        ->assertJsonPath('data.monitors.0.status', 'degraded');
});

it('sets the threshold', function (): void {
    $api = $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);

    $api->putJson("/api/v1/monitors/{$this->monitor->id}", ['degraded_threshold_ms' => 2500])->assertOk()->assertJsonPath('data.degraded_threshold_ms', 2500);
    $api->putJson("/api/v1/monitors/{$this->monitor->id}", ['degraded_threshold_ms' => 10])->assertUnprocessable();
    $api->getJson('/api/v1/monitors?status=degraded')->assertOk();
});
