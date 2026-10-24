<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\MaintenanceWindow;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\Alert;
use Features\Monitoring\Shared\Alerting\AlertDispatcher;
use Features\Monitoring\Shared\Alerting\DeliverAlertJob;
use Features\Monitoring\Shared\Enums\AlertKind;
use Features\Monitoring\Shared\Jobs\CheckMonitorJob;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->freezeTime();
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'API']);
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('schedules, lists, updates and deletes maintenance windows', function (): void {
    $response = ($this->api)()->postJson('/api/v1/maintenance-windows', [
        'title' => 'Database upgrade',
        'description' => 'Postgres 17.',
        'starts_at' => now()->addDay()->toIso8601String(),
        'ends_at' => now()->addDay()->addHours(2)->toIso8601String(),
        'monitor_ids' => [$this->monitor->id],
    ])->assertCreated()
        ->assertJsonPath('data.status', 'scheduled')
        ->assertJsonPath('data.monitors', [['id' => $this->monitor->id, 'name' => 'API']])
        ->assertJsonPath('data.created_by', $this->owner->id);

    $id = $response->json('data.id');

    ($this->api)(MonitoringFixtures::member($this->organization))->getJson('/api/v1/maintenance-windows')->assertOk()->assertJsonCount(1, 'data');
    ($this->api)()->getJson('/api/v1/maintenance-windows?status=in_progress')->assertJsonCount(0, 'data');

    ($this->api)()->putJson("/api/v1/maintenance-windows/{$id}", ['starts_at' => now()->subMinute()->toIso8601String()])
        ->assertOk()->assertJsonPath('data.status', 'in_progress');
    ($this->api)()->getJson("/api/v1/maintenance-windows/{$id}")->assertOk()->assertJsonPath('data.title', 'Database upgrade');

    ($this->api)()->deleteJson("/api/v1/maintenance-windows/{$id}")->assertNoContent();
    expect(MaintenanceWindow::query()->withoutOrganization()->count())->toBe(0);
});

it('validates maintenance windows', function (): void {
    ($this->api)()->postJson('/api/v1/maintenance-windows', ['starts_at' => now()->toIso8601String(), 'ends_at' => now()->subHour()->toIso8601String(), 'monitor_ids' => []])
        ->assertUnprocessable()->assertJsonValidationErrors(['title', 'ends_at', 'monitor_ids']);

    ($this->api)()->postJson('/api/v1/maintenance-windows', [
        'title' => 'Too long', 'starts_at' => now()->toIso8601String(), 'ends_at' => now()->addDays(40)->toIso8601String(),
        'monitor_ids' => [$this->monitor->id],
    ])->assertUnprocessable()->assertJsonValidationErrors(['ends_at']);

    ($this->api)()->postJson('/api/v1/maintenance-windows', [
        'title' => 'Foreign', 'starts_at' => now()->toIso8601String(), 'ends_at' => now()->addHour()->toIso8601String(),
        'monitor_ids' => [Monitor::factory()->create()->id],
    ])->assertUnprocessable()->assertJsonValidationErrors(['monitor_ids']);

    ($this->api)(MonitoringFixtures::member($this->organization))->postJson('/api/v1/maintenance-windows', [])->assertForbidden();
});

it('does not check or alert monitors under maintenance', function (): void {
    Queue::fake([CheckMonitorJob::class, DeliverAlertJob::class]);
    NotificationChannel::factory()->forOrganization($this->organization)->create();
    $other = Monitor::factory()->forOrganization($this->organization)->create();
    MaintenanceWindow::factory()->forOrganization($this->organization)->active()->create()->monitors()->attach($this->monitor);
    MaintenanceWindow::factory()->forOrganization($this->organization)->create()->monitors()->attach($other);

    Artisan::call('monitors:dispatch');

    Queue::assertPushed(CheckMonitorJob::class, 1);
    Queue::assertPushed(CheckMonitorJob::class, fn ($job) => $job->monitorId === $other->id);

    Http::fake();
    dispatch_sync(new CheckMonitorJob($this->monitor->id));
    Http::assertNothingSent();

    app(AlertDispatcher::class)->dispatch(Alert::forMonitor(AlertKind::MONITOR_DOWN, $this->monitor, null, 'now'));
    app(AlertDispatcher::class)->dispatch(Alert::forMonitor(AlertKind::CERTIFICATE_EXPIRING, $this->monitor, null, 'now', ['days_left' => 3]));
    expect(Queue::pushed(DeliverAlertJob::class)->map(fn ($job) => $job->alert->kind)->all())->toBe([AlertKind::CERTIFICATE_EXPIRING]);
});

it('announces maintenance on status pages', function (): void {
    $page = StatusPage::factory()->forOrganization($this->organization)->create(['slug' => 'acme']);
    $page->monitors()->attach($this->monitor, ['sort_order' => 0]);
    $hidden = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Internal']);
    $window = MaintenanceWindow::factory()->forOrganization($this->organization)->create(['title' => 'Upgrade', 'starts_at' => now()->addDays(2), 'ends_at' => now()->addDays(2)->addHour()]);
    $window->monitors()->attach([$this->monitor->id, $hidden->id]);
    MaintenanceWindow::factory()->forOrganization($this->organization)->create(['starts_at' => now()->addDays(20), 'ends_at' => now()->addDays(21)])->monitors()->attach($this->monitor);

    $this->getJson('/api/v1/public/status-pages/acme')
        ->assertJsonPath('data.status', 'operational')
        ->assertJsonCount(1, 'data.maintenances')
        ->assertJsonPath('data.maintenances.0.title', 'Upgrade')
        ->assertJsonPath('data.maintenances.0.status', 'scheduled')
        ->assertJsonPath('data.maintenances.0.monitors', ['API']);

    ($this->api)()->putJson("/api/v1/maintenance-windows/{$window->id}", ['starts_at' => now()->subMinute()->toIso8601String()])->assertOk();

    $this->getJson('/api/v1/public/status-pages/acme')
        ->assertJsonPath('data.status', 'maintenance')
        ->assertJsonPath('data.monitors.0.status', 'maintenance')
        ->assertJsonPath('data.maintenances.0.status', 'in_progress');
});
