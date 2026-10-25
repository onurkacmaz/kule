<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Enums\MonitorStatus;
use Features\Monitoring\Shared\Jobs\CheckMonitorJob;
use Features\Monitoring\Shared\Support\CheckRegions;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config(['monitoring.regions' => ['eu' => 'Europe', 'us' => 'United States']]);
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->up()->due()->create(['failure_threshold' => 1]);
});

it('parses the configured regions', function (): void {
    expect(CheckRegions::parse('eu=Europe (Frankfurt), US=United States ,bad id=x,'))->toBe(['eu' => 'Europe (Frankfurt)', 'us' => 'United States'])
        ->and(CheckRegions::parse(null))->toBe([]);
});

it('queues checks on the queue of a region', function (): void {
    Queue::fake();

    $this->artisan('monitors:dispatch')->assertSuccessful();

    Queue::assertPushed(CheckMonitorJob::class, fn (CheckMonitorJob $job) => in_array($job->region, ['eu', 'us'], true)
        && $job->queue === "checks-{$job->region}"
        && ! $job->confirming);
});

it('confirms a failure from another region before recording it', function (): void {
    Queue::fake();
    Http::fake(['*' => Http::response('down', 503)]);

    app()->call([new CheckMonitorJob($this->monitor->id, 'eu'), 'handle']);

    expect(MonitorCheck::query()->withoutOrganization()->count())->toBe(0);
    Queue::assertPushed(CheckMonitorJob::class, fn (CheckMonitorJob $job) => $job->region === 'us' && $job->confirming && $job->queue === 'checks-us');
});

it('records the confirmation with its region', function (bool $stillDown): void {
    Http::fake(['*' => Http::response('', $stillDown ? 503 : 200)]);

    dispatch_sync(new CheckMonitorJob($this->monitor->id, 'us', true));

    $check = MonitorCheck::query()->withoutOrganization()->sole();
    expect($check->region)->toBe('us')
        ->and($this->monitor->fresh()->status)->toBe($stillDown ? MonitorStatus::DOWN : MonitorStatus::UP);
})->with([true, false]);

it('records failures at once when a monitor uses one region', function (): void {
    Http::fake(['*' => Http::response('', 503)]);
    $this->monitor->forceFill(['regions' => ['eu']])->save();

    dispatch_sync(new CheckMonitorJob($this->monitor->id, 'eu'));

    expect($this->monitor->fresh()->status)->toBe(MonitorStatus::DOWN);
});

it('lets monitors pick their regions and lists them in the usage', function (): void {
    $api = $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);

    $api->putJson("/api/v1/monitors/{$this->monitor->id}", ['regions' => ['us']])->assertOk()->assertJsonPath('data.regions', ['us']);
    $api->putJson("/api/v1/monitors/{$this->monitor->id}", ['regions' => ['mars']])->assertUnprocessable();
    $api->getJson('/api/v1/monitoring/usage')->assertJsonPath('data.regions', [['id' => 'eu', 'name' => 'Europe'], ['id' => 'us', 'name' => 'United States']]);
});
