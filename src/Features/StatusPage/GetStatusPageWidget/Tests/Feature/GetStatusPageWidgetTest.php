<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\IncidentUpdate;
use Features\Monitoring\Infrastructure\Eloquent\Models\MaintenanceWindow;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Support\PublicStatusPageAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->freezeTime();
    config(['monitoring.status_page_cache_seconds' => 0]);

    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->page = StatusPage::factory()->forOrganization($this->organization)->create([
        'title' => 'Acme Status',
        'slug' => 'acme',
    ]);
});

it('returns each public overall status', function (array $monitorStatuses, bool $withMaintenance, string $expected): void {
    $monitors = [];
    foreach ($monitorStatuses as $index => $status) {
        $monitor = Monitor::factory()->forOrganization($this->organization)->create(['status' => $status]);
        $this->page->monitors()->attach($monitor->id, ['sort_order' => $index]);
        $monitors[] = $monitor;
    }

    if ($withMaintenance) {
        $maintenance = MaintenanceWindow::factory()->forOrganization($this->organization)->active()->create();
        $maintenance->monitors()->attach($monitors[0]->id);
    }

    $this->getJson('/api/v1/public/status-pages/acme/widget')
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertHeader('Cache-Control', 'max-age=60, public')
        ->assertJsonPath('status', $expected)
        ->assertJsonPath('name', 'Acme Status')
        ->assertJsonPath('url', $this->page->publicUrl())
        ->assertJsonPath('updated_at', now()->toIso8601String());
})->with([
    'operational' => [['up', 'up', 'pending'], false, 'operational'],
    'degraded performance' => [['up', 'degraded'], false, 'degraded_performance'],
    'partial outage' => [['up', 'down'], false, 'partial_outage'],
    'major outage' => [['down', 'down'], false, 'major_outage'],
    'maintenance' => [['up'], true, 'maintenance'],
]);

it('allows cross origin embedding with public cache headers', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->up()->create();
    $this->page->monitors()->attach($monitor->id);

    $this->getJson('/api/v1/public/status-pages/acme/widget')
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertHeader('Cache-Control', 'max-age=60, public');
});

it('keeps the wildcard origin when the API allows a single origin', function (): void {
    // With exactly one allowed origin the CORS middleware writes it on every api/* response.
    config(['cors.allowed_origins' => ['https://kule.watch']]);

    $this->withHeader('Origin', 'https://customer.example')
        ->getJson('/api/v1/public/status-pages/acme/widget')
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*');
});

it('locked page returns 404', function (): void {
    $this->page->forceFill(['password' => 'secret'])->save();

    $this->withHeader(PublicStatusPageAccess::TOKEN_HEADER, $this->page->accessToken())
        ->getJson('/api/v1/public/status-pages/acme/widget')
        ->assertNotFound();
});

it('does not include incident text in the body', function (): void {
    $monitor = Monitor::factory()->forOrganization($this->organization)->down()->create(['name' => 'Internal API']);
    $this->page->monitors()->attach($monitor->id);
    $incident = Incident::factory()->forMonitor($monitor)->create([
        'title' => 'Sensitive incident title',
        'postmortem' => 'Sensitive postmortem text',
        'postmortem_published_at' => now(),
    ]);
    IncidentUpdate::factory()->forIncident($incident)->create(['message' => 'Sensitive update text']);

    $response = $this->getJson('/api/v1/public/status-pages/acme/widget')
        ->assertOk()
        ->assertExactJson([
            'status' => 'major_outage',
            'name' => 'Acme Status',
            'url' => $this->page->publicUrl(),
            'updated_at' => now()->toIso8601String(),
        ]);

    expect($response->getContent())
        ->not->toContain('Sensitive incident title')
        ->not->toContain('Sensitive update text')
        ->not->toContain('Sensitive postmortem text')
        ->not->toContain('Internal API');
});
