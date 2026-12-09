<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\CheckStatus;
use Features\Monitoring\Shared\Enums\IncidentStatus;
use Features\Monitoring\Shared\Enums\MonitorStatus;
use Features\Monitoring\Shared\Events\MonitorRecovered;
use Features\Monitoring\Shared\Events\MonitorWentDown;
use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\MonitorStatusRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Event::fake([MonitorWentDown::class, MonitorRecovered::class]);
    $this->recorder = app(MonitorStatusRecorder::class);
});

it('marks a pending monitor up without an event', function (): void {
    $monitor = Monitor::factory()->create();

    $check = $this->recorder->record($monitor, CheckResult::up(200, 87));

    expect($check->organization_id)->toBe($monitor->organization_id)
        ->and($check->response_time_ms)->toBe(87)
        ->and($monitor->fresh()->status)->toBe(MonitorStatus::UP)
        ->and($monitor->fresh()->last_checked_at)->not->toBeNull();

    Event::assertNothingDispatched();
});

it('waits for the failure threshold before opening an incident', function (): void {
    $monitor = Monitor::factory()->up()->create(['failure_threshold' => 3]);

    $this->recorder->record($monitor, CheckResult::down('HTTP 500'));
    $this->recorder->record($monitor, CheckResult::down('HTTP 500'));

    expect($monitor->fresh()->status)->toBe(MonitorStatus::UP)
        ->and($monitor->fresh()->consecutive_failures)->toBe(2)
        ->and(Incident::query()->withoutOrganization()->count())->toBe(0);

    $this->recorder->record($monitor, CheckResult::down('HTTP 503'));

    $incident = Incident::query()->withoutOrganization()->sole();

    expect($monitor->fresh()->status)->toBe(MonitorStatus::DOWN)
        ->and($incident->cause)->toBe('HTTP 503')
        ->and($incident->status)->toBe(IncidentStatus::OPEN);

    Event::assertDispatchedTimes(MonitorWentDown::class, 1);

    // Further failures do not open more incidents.
    $this->recorder->record($monitor, CheckResult::down('HTTP 503'));

    expect(Incident::query()->withoutOrganization()->count())->toBe(1);
    Event::assertDispatchedTimes(MonitorWentDown::class, 1);
});

it('resets the failure count after a success', function (): void {
    $monitor = Monitor::factory()->up()->create(['failure_threshold' => 2]);

    $this->recorder->record($monitor, CheckResult::down('HTTP 500'));
    $this->recorder->record($monitor, CheckResult::up(200));
    $this->recorder->record($monitor, CheckResult::down('HTTP 500'));

    expect($monitor->fresh()->status)->toBe(MonitorStatus::UP)
        ->and($monitor->fresh()->consecutive_failures)->toBe(1);
});

it('resolves the open incident when the monitor recovers', function (): void {
    // A second ticking over between the two checks would make the duration 301.
    $this->freezeSecond();
    $monitor = Monitor::factory()->up()->create(['failure_threshold' => 1]);

    $this->recorder->record($monitor, CheckResult::down('Timeout'));
    $this->travel(5)->minutes();
    $this->recorder->record($monitor, CheckResult::up(200));

    $incident = Incident::query()->withoutOrganization()->sole();

    expect($monitor->fresh()->status)->toBe(MonitorStatus::UP)
        ->and($incident->status)->toBe(IncidentStatus::RESOLVED)
        ->and($incident->durationInSeconds())->toBe(300);

    Event::assertDispatched(MonitorRecovered::class, fn ($event) => $event->incident->is($incident));
});

it('recovers monitors whose incident is missing', function (): void {
    $monitor = Monitor::factory()->down()->create();

    $this->recorder->record($monitor, CheckResult::up());

    Event::assertDispatched(MonitorRecovered::class, fn ($event) => $event->incident === null);
});

it('records an unknown check without touching the monitor', function (): void {
    $monitor = Monitor::factory()->up()->create(['failure_threshold' => 1]);

    $check = $this->recorder->record($monitor, CheckResult::unknown('The browser runner could not be reached.'));

    expect($check->status)->toBe(CheckStatus::UNKNOWN)
        ->and($check->error)->toBe('The browser runner could not be reached.')
        ->and($monitor->fresh()->status)->toBe(MonitorStatus::UP)
        ->and($monitor->fresh()->consecutive_failures)->toBe(0)
        ->and(Incident::query()->withoutOrganization()->count())->toBe(0);

    Event::assertNotDispatched(MonitorWentDown::class);
});

it('does not count unknown checks as failures', function (): void {
    $monitor = Monitor::factory()->up()->create(['failure_threshold' => 1]);

    $this->recorder->record($monitor, CheckResult::unknown('The browser runner could not be reached.'));
    $this->recorder->record($monitor, CheckResult::up(200));

    expect($monitor->fresh()->status)->toBe(MonitorStatus::UP)
        ->and($monitor->fresh()->consecutive_failures)->toBe(0)
        ->and($monitor->fresh()->consecutive_slow_checks)->toBe(0)
        ->and(Incident::query()->withoutOrganization()->count())->toBe(0);
});

it('alerts the operators once when the runner is unreachable twice in a row', function (): void {
    Log::spy();

    $monitor = Monitor::factory()->up()->create();

    $this->recorder->record($monitor, CheckResult::unknown('The browser runner could not be reached.'));

    Log::shouldNotHaveReceived('error');

    // A second consecutive unreachable check: the runner is broken, not the
    // customer's site, and operators hear about it (customers never do).
    $this->recorder->record($monitor, CheckResult::unknown('The browser runner could not be reached.'));

    Log::shouldHaveReceived('error')->once();

    // An intervening successful check resets the streak.
    $this->recorder->record($monitor, CheckResult::up(200));
    $this->recorder->record($monitor, CheckResult::unknown('The browser runner could not be reached.'));

    Log::shouldHaveReceived('error')->once();
});
