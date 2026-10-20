<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\MonitoringPermissions;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization('free');
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('creates a status page with ordered monitors', function (): void {
    $website = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'Website']);
    $api = Monitor::factory()->forOrganization($this->organization)->create(['name' => 'API']);

    ($this->api)()->postJson('/api/v1/status-pages', [
        'title' => 'Acme Status',
        'slug' => 'acme',
        'description' => 'Live status of Acme services.',
        'monitor_ids' => [$api->id, $website->id],
    ])->assertCreated()
        ->assertJsonPath('data.slug', 'acme')
        ->assertJsonPath('data.is_public', true)
        ->assertJsonPath('data.public_url', rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/').'/status/acme')
        ->assertJsonPath('data.monitors.0.name', 'API')
        ->assertJsonPath('data.monitors.1.name', 'Website')
        ->assertJsonPath('data.monitors.1.sort_order', 1);

    expect(StatusPage::query()->withoutOrganization()->sole()->organization_id)->toBe($this->organization->id);
});

it('stops at the plan status page limit', function (): void {
    StatusPage::factory()->forOrganization($this->organization)->create();

    ($this->api)()->postJson('/api/v1/status-pages', ['title' => 'Second', 'slug' => 'second'])
        ->assertStatus(429)
        ->assertJsonPath('resource', 'status_pages')
        ->assertJsonPath('limit', 1);
});

it('refuses monitors of other organizations', function (): void {
    $foreign = Monitor::factory()->create();

    ($this->api)()->postJson('/api/v1/status-pages', ['title' => 'Status', 'slug' => 'status', 'monitor_ids' => [$foreign->id]])
        ->assertUnprocessable()
        ->assertJsonPath('message', "Unknown monitors: {$foreign->id}.");

    expect(StatusPage::query()->withoutOrganization()->count())->toBe(0);
});

it('requires a plan with custom branding to brand the page', function (): void {
    ($this->api)()->postJson('/api/v1/status-pages', [
        'title' => 'Status',
        'slug' => 'status',
        'branding' => ['logo_url' => 'https://cdn.example.com/logo.png', 'accent_color' => '#ff6600'],
    ])->assertStatus(402);

    ($this->api)()->postJson('/api/v1/status-pages', [
        'title' => 'Status',
        'slug' => 'status',
        'branding' => ['logo_url' => null, 'accent_color' => null],
    ])->assertCreated();
});

it('stores the branding on plans that include it', function (): void {
    $this->organization->subscriptions()->delete();
    MonitoringFixtures::subscribe($this->organization, 'pro-monthly');

    ($this->api)()->postJson('/api/v1/status-pages', [
        'title' => 'Status',
        'slug' => 'status',
        'branding' => ['logo_url' => 'https://cdn.example.com/logo.png', 'accent_color' => '#FF6600'],
    ])->assertCreated()
        ->assertJsonPath('data.branding', ['logo_url' => 'https://cdn.example.com/logo.png', 'accent_color' => '#FF6600']);
});

it('validates the payload', function (): void {
    StatusPage::factory()->create(['slug' => 'taken']);

    ($this->api)()->postJson('/api/v1/status-pages', [
        'slug' => 'taken',
        'monitor_ids' => ['nope'],
        'branding' => ['logo_url' => 'http://insecure.example.com/logo.png', 'accent_color' => 'orange', 'font' => 'Comic Sans'],
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['title', 'slug', 'monitor_ids.0', 'branding', 'branding.logo_url', 'branding.accent_color']);

    ($this->api)()->postJson('/api/v1/status-pages', ['title' => 'Status', 'slug' => 'Not A Slug'])
        ->assertJsonValidationErrors('slug');
});

it('requires the status-pages.manage permission', function (): void {
    ($this->api)(MonitoringFixtures::member($this->organization))
        ->postJson('/api/v1/status-pages', ['title' => 'Status', 'slug' => 'status'])
        ->assertForbidden();

    ($this->api)(MonitoringFixtures::member($this->organization, 'comms', [MonitoringPermissions::MANAGE_STATUS_PAGES]))
        ->postJson('/api/v1/status-pages', ['title' => 'Status', 'slug' => 'status'])
        ->assertCreated();
});
