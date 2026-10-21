<?php

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Enums\MonitorStatus;
use Features\Monitoring\Shared\Jobs\CheckMonitorJob;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Infrastructure\Eloquent\Models\Subscription;
use Features\Subscription\Shared\Support\UsageTracker;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    // Assertions compare timestamps computed by the code under test and by
    // the test itself: keep both on the same second.
    $this->freezeTime();
});

it('queues a check for every due monitor and meters the requests', function (): void {
    Queue::fake();

    $organization = Organization::factory()->create();
    $due = Monitor::factory()->forOrganization($organization)->due()->create(['interval_seconds' => 120]);
    $new = Monitor::factory()->forOrganization($organization)->create(['next_check_at' => null]);
    $heartbeat = Monitor::factory()->forOrganization($organization)->heartbeat()->due()->create();
    $notDue = Monitor::factory()->forOrganization($organization)->create(['next_check_at' => now()->addMinute()]);
    $paused = Monitor::factory()->forOrganization($organization)->paused()->due()->create();
    $inactive = Monitor::factory()->forOrganization(Organization::factory()->inactive()->create())->due()->create();
    $deletedOrganization = Organization::factory()->create();
    $orphan = Monitor::factory()->forOrganization($deletedOrganization)->due()->create();
    $deletedOrganization->delete();

    $this->artisan('monitors:dispatch')->expectsOutput('Dispatched 3 check(s).')->assertSuccessful();

    $queued = collect(Queue::pushed(CheckMonitorJob::class))->pluck('monitorId')->sort()->values()->all();

    expect($queued)->toBe(collect([$due->id, $new->id, $heartbeat->id])->sort()->values()->all())
        ->and($due->fresh()->next_check_at->timestamp)->toBe(now()->addSeconds(120)->timestamp)
        ->and($heartbeat->fresh()->next_check_at->timestamp)->toBe(now()->addSeconds(360)->timestamp)
        ->and((new UsageTracker($organization))->getCurrentPeriodTotal('checks'))->toBe(2);

    // Claimed monitors are not queued twice.
    $this->artisan('monitors:dispatch')->expectsOutput('Dispatched 0 check(s).');
});

it('limits the number of monitors per run', function (): void {
    Queue::fake();
    config(['monitoring.dispatch_batch_size' => 2]);
    Monitor::factory()->count(3)->due()->create();

    $this->artisan('monitors:dispatch')->expectsOutput('Dispatched 2 check(s).');
});

it('runs the queued checks', function (): void {
    Http::fake(['*' => Http::response('down', 500)]);
    $monitor = Monitor::factory()->up()->due()->create(['failure_threshold' => 1]);

    $this->artisan('monitors:dispatch')->assertSuccessful();

    expect($monitor->fresh()->status)->toBe(MonitorStatus::DOWN)
        ->and($monitor->checks()->withoutOrganization()->count())->toBe(1);
});

it('skips monitors that were paused or deleted after being queued', function (): void {
    Http::fake();
    $paused = Monitor::factory()->paused()->create();
    $deleted = Monitor::factory()->create();
    $deleted->delete();

    CheckMonitorJob::dispatchSync($paused->id);
    CheckMonitorJob::dispatchSync($deleted->id);

    Http::assertNothingSent();
    expect(MonitorCheck::query()->withoutOrganization()->count())->toBe(0);
});

it('skips heartbeat checks when a ping arrived in time', function (): void {
    $monitor = Monitor::factory()->heartbeat()->up()->create(['interval_seconds' => 60, 'last_heartbeat_at' => now()->subSeconds(30)]);

    CheckMonitorJob::dispatchSync($monitor->id);

    expect($monitor->fresh()->status)->toBe(MonitorStatus::UP);

    $monitor->forceFill(['last_heartbeat_at' => now()->subMinutes(5)])->save();

    CheckMonitorJob::dispatchSync($monitor->id);

    expect($monitor->fresh()->status)->toBe(MonitorStatus::DOWN);
});

it('prunes checks older than the plan retention', function (): void {
    [, $free] = MonitoringFixtures::organization('free');
    [, $pro] = MonitoringFixtures::organization('pro-monthly');
    $freeMonitor = Monitor::factory()->forOrganization($free)->create();
    $proMonitor = Monitor::factory()->forOrganization($pro)->create();

    MonitorCheck::factory()->forMonitor($freeMonitor)->create(['checked_at' => now()->subDays(8)]);
    MonitorCheck::factory()->forMonitor($freeMonitor)->create(['checked_at' => now()->subDays(6)]);
    MonitorCheck::factory()->forMonitor($proMonitor)->create(['checked_at' => now()->subDays(30)]);
    MonitorCheck::factory()->forMonitor($proMonitor)->create(['checked_at' => now()->subDays(91)]);

    $unlimited = Organization::factory()->create();
    Subscription::factory()->create([
        'organization_id' => $unlimited->id,
        'plan_id' => Plan::factory()->create(['limits' => ['check_retention_days' => -1]])->id,
    ]);
    MonitorCheck::factory()->forMonitor(Monitor::factory()->forOrganization($unlimited)->create())->create(['checked_at' => now()->subYears(2)]);

    $this->artisan('monitors:prune-checks')->expectsOutput('Deleted 2 check(s).')->assertSuccessful();

    expect(MonitorCheck::query()->forOrganization($free->id)->count())->toBe(1)
        ->and(MonitorCheck::query()->forOrganization($pro->id)->count())->toBe(1)
        ->and(MonitorCheck::query()->forOrganization($unlimited->id)->count())->toBe(1);
});

it('schedules the monitoring commands', function (): void {
    $commands = collect(app(Schedule::class)->events())->map(fn ($event) => $event->command)->implode("\n");

    expect($commands)->toContain('monitors:dispatch')
        ->and($commands)->toContain('monitors:prune-checks');
});
