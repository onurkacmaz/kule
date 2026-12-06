<?php

use App\Models\OrganizationSetting;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\IncidentUpdate;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Notifications\MonitorDownNotification;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

// Turkish stays translated and saved, but is not offered: APP_SUPPORTED_LOCALES=en.

beforeEach(function (): void {
    config(['app.supported_locales' => ['en'], 'monitoring.status_page_cache_seconds' => 0]);
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
});

it('e-mails a user saved as Turkish in English', function (): void {
    Notification::fake();
    $this->owner->forceFill(['locale' => 'tr'])->save();
    $monitor = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Checkout']);
    $incident = Incident::factory()->forMonitor($monitor)->create(['cause' => 'HTTP 503']);

    expect($this->owner->preferredLocale())->toBeNull();

    $this->owner->notify(new MonitorDownNotification($monitor, $incident, '2026-10-21 10:46:51'));

    Notification::assertSentTo($this->owner, MonitorDownNotification::class, function ($notification, $channels, $notifiable, $locale) {
        app()->setLocale($locale ?? config('app.locale'));

        return ($locale ?? 'en') === 'en' && $notification->toMail($notifiable)->subject === '[Down] Checkout';
    });
});

it('still e-mails in a saved language that is offered', function (): void {
    config(['app.supported_locales' => ['en', 'tr']]);
    $this->owner->forceFill(['locale' => 'tr'])->save();

    expect($this->owner->preferredLocale())->toBe('tr');
});

it('reads an organization saved as Turkish as English', function (): void {
    OrganizationSetting::factory()->create(['organization_id' => $this->organization->id, 'locale' => 'tr']);

    expect((new OrganizationPreferences($this->organization))->locale())->toBe('en');

    config(['app.supported_locales' => ['en', 'tr']]);

    expect((new OrganizationPreferences($this->organization->fresh()))->locale())->toBe('tr');
});

it('shows a status page saved as Turkish in English', function (): void {
    $page = StatusPage::factory()->forOrganization($this->organization)->create(['slug' => 'acme', 'language' => 'tr']);
    $monitor = Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'API']);
    $page->monitors()->attach($monitor->id, ['sort_order' => 0]);
    $incident = Incident::factory()->forMonitor($monitor)->create(['title' => null]);
    IncidentUpdate::factory()->forIncident($incident)->create(['status' => 'investigating']);

    $this->getJson('/api/v1/public/status-pages/acme')->assertOk()->assertJsonPath('data.language', 'en');

    $this->get('/api/v1/public/status-pages/acme/feed.atom')
        ->assertOk()
        ->assertSee('API: Investigating')
        ->assertDontSee('İnceleniyor');
});
