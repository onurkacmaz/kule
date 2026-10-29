<?php

use App\Models\OrganizationSetting;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\IncidentUpdate;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    // Assertions compare timestamps computed by the code under test and by
    // the test itself: keep both on the same second.
    $this->freezeTime();

    config(['monitoring.status_page_cache_seconds' => 0]);
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->page = StatusPage::factory()->forOrganization($this->organization)->create([
        'title' => 'Acme Status',
        'slug' => 'acme',
        'logo_url' => 'https://cdn.example.com/logo.png',
        'accent_color' => '#ff6600',
    ]);
});

function showOnPage(StatusPage $page, Monitor ...$monitors): void
{
    foreach ($monitors as $index => $monitor) {
        $page->monitors()->attach($monitor->id, ['sort_order' => $index]);
    }
}

it('shows the public status without authentication', function (): void {
    $website = Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'Website', 'url' => 'https://internal-name.example.com']);
    $api = Monitor::factory()->forOrganization($this->organization)->down()->create(['name' => 'API']);
    showOnPage($this->page, $website, $api);

    MonitorCheck::factory()->forMonitor($website)->count(3)->create(['checked_at' => now()->subHour()]);
    MonitorCheck::factory()->forMonitor($website)->failed()->create(['checked_at' => now()->subHour()]);
    Incident::factory()->forMonitor($api)->create(['cause' => 'Connection refused by 10.0.0.12']);
    Incident::factory()->forMonitor($website)->resolved()->create(['started_at' => now()->subDays(2), 'resolved_at' => now()->subDays(2)->addMinutes(5)]);
    Incident::factory()->forMonitor($website)->resolved()->create(['started_at' => now()->subDays(20), 'resolved_at' => now()->subDays(20)]);

    $response = $this->getJson('/api/v1/public/status-pages/acme')
        ->assertOk()
        ->assertJsonPath('data.title', 'Acme Status')
        ->assertJsonPath('data.status', 'partial_outage')
        ->assertJsonPath('data.timezone', 'UTC')
        ->assertJsonPath('data.monitors.0.name', 'Website')
        ->assertJsonPath('data.monitors.0.status', 'operational')
        ->assertJsonPath('data.monitors.0.uptime_percentage', 75)
        ->assertJsonPath('data.monitors.1.status', 'outage')
        ->assertJsonCount(30, 'data.monitors.0.history')
        ->assertJsonCount(2, 'data.incidents')
        ->assertJsonPath('data.incidents.0.monitor', 'API')
        ->assertJsonPath('data.incidents.0.status', 'open')
        ->assertJsonPath('data.incidents.1.duration_seconds', 300)
        ->assertJsonPath('data.branding', null);

    // Nothing internal leaks to visitors.
    expect($response->getContent())->not->toContain('internal-name')
        ->not->toContain('10.0.0.12')
        ->not->toContain($this->organization->id);
});

it('shows the title of incidents and the updates posted on them', function (): void {
    $api = Monitor::factory()->forOrganization($this->organization)->down()->create(['name' => 'API']);
    showOnPage($this->page, $api);
    $incident = Incident::factory()->forMonitor($api)->create(['title' => 'Payments are failing', 'started_at' => now()->subHour()]);
    IncidentUpdate::factory()->forIncident($incident)->create(['status' => 'investigating', 'message' => 'Looking into it.', 'created_at' => now()->subMinutes(50)]);
    IncidentUpdate::factory()->forIncident($incident)->create(['status' => 'identified', 'message' => 'A bad deploy, rolling back.', 'created_at' => now()->subMinutes(20)]);
    Incident::factory()->forMonitor($api)->resolved()->create(['started_at' => now()->subDays(2)]);

    $this->getJson('/api/v1/public/status-pages/acme')
        ->assertOk()
        ->assertJsonPath('data.incidents.0.title', 'Payments are failing')
        ->assertJsonPath('data.incidents.0.monitor', 'API')
        ->assertJsonCount(2, 'data.incidents.0.updates')
        ->assertJsonPath('data.incidents.0.updates.0', [
            'status' => 'identified',
            'message' => 'A bad deploy, rolling back.',
            'created_at' => now()->subMinutes(20)->toIso8601String(),
        ])
        ->assertJsonPath('data.incidents.0.updates.1.status', 'investigating')
        ->assertJsonPath('data.incidents.1.title', null)
        ->assertJsonPath('data.incidents.1.updates', []);
});

it('summarizes the overall status', function (array $statuses, string $expected): void {
    foreach ($statuses as $status) {
        showOnPage($this->page, Monitor::factory()->forOrganization($this->organization)->create(['status' => $status]));
    }

    $this->getJson('/api/v1/public/status-pages/acme')->assertJsonPath('data.status', $expected);
})->with([
    'no monitors' => [[], 'unknown'],
    'only pending' => [['pending'], 'unknown'],
    'all up' => [['up', 'up', 'pending'], 'operational'],
    'some down' => [['up', 'down'], 'partial_outage'],
    'all down' => [['down', 'down'], 'major_outage'],
]);

it('hides paused monitors', function (): void {
    showOnPage($this->page, Monitor::factory()->forOrganization($this->organization)->paused()->down()->create());

    $this->getJson('/api/v1/public/status-pages/acme')
        ->assertJsonPath('data.status', 'unknown')
        ->assertJsonCount(0, 'data.monitors');
});

it('shows the branding with the plan feature and the organization flag', function (): void {
    OrganizationSetting::factory()->create([
        'organization_id' => $this->organization->id,
        'timezone' => 'Europe/Berlin',
        'feature_flags' => ['custom_branding' => true],
    ]);

    $this->getJson('/api/v1/public/status-pages/acme')
        ->assertJsonPath('data.timezone', 'Europe/Berlin')
        ->assertJsonPath('data.branding', ['logo_url' => 'https://cdn.example.com/logo.png', 'accent_color' => '#ff6600']);

    $this->organization->subscriptions()->delete();
    MonitoringFixtures::subscribe($this->organization, 'free');

    $this->getJson('/api/v1/public/status-pages/acme')->assertJsonPath('data.branding', null);
});

it('hides private pages, pages of inactive organizations and unknown slugs', function (): void {
    StatusPage::factory()->private()->create(['slug' => 'secret']);
    $inactive = StatusPage::factory()->create(['slug' => 'inactive']);
    $inactive->organization->forceFill(['is_active' => false])->save();

    $this->getJson('/api/v1/public/status-pages/secret')->assertNotFound();
    $this->getJson('/api/v1/public/status-pages/inactive')->assertNotFound();
    $this->getJson('/api/v1/public/status-pages/missing')->assertNotFound();
    $this->getJson('/api/v1/public/status-pages/NOT_A_SLUG')->assertNotFound();
});

it('caches the public page until the page or its monitors change', function (): void {
    config(['monitoring.status_page_cache_seconds' => 300]);
    $monitor = Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'Website']);
    $other = Monitor::factory()->forOrganization($this->organization)->up()->create();
    showOnPage($this->page, $monitor);
    $show = fn () => $this->getJson('/api/v1/public/status-pages/acme')->assertOk();

    $show()->assertJsonPath('data.monitors.0.uptime_percentage', null);

    // New check results only show once the cache expires.
    MonitorCheck::factory()->forMonitor($monitor)->create(['checked_at' => now()->subMinute()]);
    $show()->assertJsonPath('data.monitors.0.uptime_percentage', null);

    // A status change of a monitor on the page shows right away.
    $monitor->forceFill(['status' => 'down'])->save();
    $show()->assertJsonPath('data.status', 'major_outage')
        ->assertJsonPath('data.monitors.0.uptime_percentage', 100);

    $monitor->forceFill(['name' => 'Shop'])->save();
    $show()->assertJsonPath('data.monitors.0.name', 'Shop');

    // Monitors that are not on the page leave it cached.
    MonitorCheck::factory()->forMonitor($monitor)->failed()->create(['checked_at' => now()->subMinute()]);
    $other->forceFill(['status' => 'down'])->save();
    $show()->assertJsonPath('data.monitors.0.uptime_percentage', 100);

    $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id)
        ->putJson("/api/v1/status-pages/{$this->page->id}", ['title' => 'Acme Systems'])
        ->assertOk();
    $show()->assertJsonPath('data.title', 'Acme Systems');

    $monitor->delete();
    $show()->assertJsonPath('data.monitors', []);
});

it('shows renamed incidents and their updates right away', function (): void {
    config(['monitoring.status_page_cache_seconds' => 300]);
    $monitor = Monitor::factory()->forOrganization($this->organization)->down()->create();
    showOnPage($this->page, $monitor);
    $incident = Incident::factory()->forMonitor($monitor)->create();
    $api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
    $show = fn () => $this->getJson('/api/v1/public/status-pages/acme')->assertOk();

    $show()->assertJsonPath('data.incidents.0.title', null);

    $api()->putJson("/api/v1/incidents/{$incident->id}", ['title' => 'Website is down'])->assertOk();
    $show()->assertJsonPath('data.incidents.0.title', 'Website is down');

    $updateId = $api()->postJson("/api/v1/incidents/{$incident->id}/updates", ['status' => 'investigating', 'message' => 'Looking into it.'])
        ->assertCreated()
        ->json('data.id');
    $show()->assertJsonPath('data.incidents.0.updates.0.message', 'Looking into it.');

    $api()->putJson("/api/v1/incidents/{$incident->id}/updates/{$updateId}", ['status' => 'monitoring'])->assertOk();
    $show()->assertJsonPath('data.incidents.0.updates.0.status', 'monitoring');

    $api()->deleteJson("/api/v1/incidents/{$incident->id}/updates/{$updateId}")->assertNoContent();
    $show()->assertJsonPath('data.incidents.0.updates', []);
});

it('removes the status pages of deleted organizations', function (): void {
    $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id)
        ->deleteJson("/api/v1/organizations/{$this->organization->id}")
        ->assertSuccessful();

    expect($this->page->fresh()->trashed())->toBeTrue();
    $this->getJson('/api/v1/public/status-pages/acme')->assertNotFound();
});

it('throttles visitors before the suspicious activity guard blocks them', function (): void {
    foreach (range(1, 60) as $ignored) {
        $this->getJson('/api/v1/public/status-pages/acme')->assertOk();
    }

    $this->getJson('/api/v1/public/status-pages/acme')->assertTooManyRequests();
});
