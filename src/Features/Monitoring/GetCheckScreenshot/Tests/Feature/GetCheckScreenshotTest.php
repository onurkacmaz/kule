<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\MonitorStatusRecorder;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const PNG = "\x89PNG\r\n\x1a\nfake-screenshot-bytes";

beforeEach(function (): void {
    config(['monitoring.browser.url' => 'http://runner.test', 'monitoring.browser.token' => 'shared-secret']);

    Storage::fake('local');

    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->monitor = Monitor::factory()->forOrganization($this->organization)->browser()->create();
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

/**
 * A failed browser check whose screenshot is on the private disk.
 */
function screenshotCheck(Monitor $monitor, array $attributes = []): MonitorCheck
{
    $check = MonitorCheck::factory()->forMonitor($monitor)->create([
        'status' => 'down',
        'checked_at' => now(),
        ...$attributes,
    ]);

    $check->forceFill(['screenshot_path' => "screenshots/{$monitor->organization_id}/{$check->id}.png"])->save();
    Storage::disk('local')->put($check->screenshot_path, PNG);

    return $check;
}

it('serves the screenshot of a failed check to its owner', function (): void {
    $check = screenshotCheck($this->monitor);

    $response = ($this->api)()->get("/api/v1/monitors/{$this->monitor->id}/checks/{$check->id}/screenshot");

    $response->assertOk()->assertHeader('Content-Type', 'image/png');
    expect($response->getContent())->toBe(PNG);
});

it('answers 404 for another organization, an unknown check or a check without a screenshot', function (): void {
    $check = screenshotCheck($this->monitor);

    [$otherOwner, $otherOrganization] = MonitoringFixtures::organization('pro-monthly');
    $otherMonitor = Monitor::factory()->forOrganization($otherOrganization)->browser()->create();

    // Another organization's monitor: not found, not forbidden.
    $this->actingAs($otherOwner, 'sanctum')
        ->withHeader('X-Organization-Id', $otherOrganization->id)
        ->getJson("/api/v1/monitors/{$otherMonitor->id}/checks/{$check->id}/screenshot")
        ->assertNotFound();

    // A check this monitor never had.
    ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}/checks/00000000-0000-0000-0000-000000000000/screenshot")
        ->assertNotFound();

    // A check that has no screenshot.
    $bare = MonitorCheck::factory()->forMonitor($this->monitor)->create(['status' => 'up']);

    ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}/checks/{$bare->id}/screenshot")
        ->assertNotFound();
});

it('tells whether a check has a screenshot', function (): void {
    $check = screenshotCheck($this->monitor);
    $bare = MonitorCheck::factory()->forMonitor($this->monitor)->create(['status' => 'up', 'checked_at' => now()->addSecond()]);

    $rows = collect(($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}/checks")->assertOk()->json('data'));

    expect($rows->firstWhere('id', $check->id)['has_screenshot'])->toBeTrue()
        ->and($rows->firstWhere('id', $bare->id)['has_screenshot'])->toBeFalse();
});

it('keeps a screenshot for a failed browser check, and nothing else', function (): void {
    $recorder = app(MonitorStatusRecorder::class);

    $failed = CheckResult::down('Step 2 "Click Pay": Could not click "#pay".')->withScreenshot(PNG);
    $passed = CheckResult::up()->withScreenshot(PNG);
    $unknown = CheckResult::unknown('The browser runner could not be reached.')->withScreenshot(PNG);

    $failedCheck = $recorder->record($this->monitor, $failed);
    $recorder->record($this->monitor, $passed);
    $recorder->record($this->monitor, $unknown);

    expect($failedCheck->screenshot_path)->toBe("screenshots/{$this->organization->id}/{$failedCheck->id}.png")
        ->and(Storage::disk('local')->exists($failedCheck->screenshot_path))->toBeTrue()
        ->and(Storage::disk('local')->get($failedCheck->screenshot_path))->toBe(PNG)
        ->and(MonitorCheck::query()->withoutOrganization()->whereNotNull('screenshot_path')->count())->toBe(1);
});

it('drops screenshots past the size cap instead of storing them', function (): void {
    $recorder = app(MonitorStatusRecorder::class);

    $oversized = CheckResult::down('Step 1: failed')->withScreenshot(str_repeat('x', 200 * 1024 + 1));

    $check = $recorder->record($this->monitor, $oversized);

    expect($check->screenshot_path)->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('prunes screenshots with their checks', function (): void {
    $expired = screenshotCheck($this->monitor, ['checked_at' => now()->subDays(91)]);
    $kept = screenshotCheck($this->monitor, ['checked_at' => now()->subDays(30)]);

    $this->artisan('monitors:prune-checks')->assertSuccessful();

    expect(MonitorCheck::query()->withoutOrganization()->pluck('id')->all())->toBe([$kept->id])
        ->and(Storage::disk('local')->exists($expired->screenshot_path))->toBeFalse()
        ->and(Storage::disk('local')->exists($kept->screenshot_path))->toBeTrue();
});

it('never serves a screenshot whose file went missing', function (): void {
    $check = screenshotCheck($this->monitor);

    Storage::disk('local')->delete($check->screenshot_path);

    ($this->api)()->getJson("/api/v1/monitors/{$this->monitor->id}/checks/{$check->id}/screenshot")
        ->assertNotFound();
});
