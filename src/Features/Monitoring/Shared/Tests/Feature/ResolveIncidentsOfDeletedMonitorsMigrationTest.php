<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('ends the incidents that were left open when their monitor was deleted', function (): void {
    $this->freezeTime();
    [, $organization] = MonitoringFixtures::organization();
    $gone = Monitor::factory()->forOrganization($organization)->down()->create();
    $live = Monitor::factory()->forOrganization($organization)->down()->create();
    $strandedA = Incident::factory()->forMonitor($gone)->create(['started_at' => now()->subDays(3)]);
    $strandedB = Incident::factory()->forMonitor($gone)->create(['started_at' => now()->subDays(2)]);
    $overAt = now()->subDays(4);
    $over = Incident::factory()->forMonitor($gone)->resolved()->create(['started_at' => now()->subDays(5), 'resolved_at' => $overAt]);
    $running = Incident::factory()->forMonitor($live)->create();

    // Deleted straight through the model, as it was before deleting a monitor ended its incidents.
    $this->travelTo(now()->addDays(2));
    $gone->delete();
    $deletedAt = now();
    $this->travelTo(now()->addDay());

    $migration = require base_path('src/Features/Monitoring/Infrastructure/Eloquent/Migrations/2026_11_28_000001_resolve_incidents_of_deleted_monitors.php');
    $migration->up();

    foreach ([$strandedA, $strandedB] as $incident) {
        expect($incident->fresh()->status->value)->toBe('resolved')
            // They end when the monitor was deleted, not when this ran.
            ->and($incident->fresh()->resolved_at->toDateTimeString())->toBe($deletedAt->toDateTimeString());
    }

    // An incident that was already over keeps the time it ended.
    expect($over->fresh()->resolved_at->toDateTimeString())->toBe($overAt->toDateTimeString())
        ->and($running->fresh()->status->value)->toBe('open')
        ->and($running->fresh()->resolved_at)->toBeNull();

    // Running it again changes nothing.
    $migration->up();
    expect($strandedA->fresh()->resolved_at->toDateTimeString())->toBe($deletedAt->toDateTimeString());
});
