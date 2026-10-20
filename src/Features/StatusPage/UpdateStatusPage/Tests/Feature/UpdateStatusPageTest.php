<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->page = StatusPage::factory()->forOrganization($this->organization)->create(['slug' => 'acme']);
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('updates a status page and replaces its monitors', function (): void {
    $first = Monitor::factory()->forOrganization($this->organization)->create();
    $second = Monitor::factory()->forOrganization($this->organization)->create();
    $this->page->monitors()->attach($first->id, ['sort_order' => 0]);

    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}", [
        'title' => 'Acme Cloud',
        'slug' => 'acme',
        'is_public' => false,
        'monitor_ids' => [$second->id],
        'branding' => ['accent_color' => '#123456'],
    ])->assertOk()
        ->assertJsonPath('data.title', 'Acme Cloud')
        ->assertJsonPath('data.is_public', false)
        ->assertJsonPath('data.branding.accent_color', '#123456')
        ->assertJsonCount(1, 'data.monitors')
        ->assertJsonPath('data.monitors.0.id', $second->id);
});

it('keeps the monitors when they are not sent', function (): void {
    $this->page->monitors()->attach(Monitor::factory()->forOrganization($this->organization)->create()->id);

    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}", ['description' => 'Hello'])
        ->assertOk()
        ->assertJsonCount(1, 'data.monitors');
});

it('rejects slugs taken by other pages', function (): void {
    StatusPage::factory()->create(['slug' => 'taken']);

    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}", ['slug' => 'taken'])
        ->assertJsonValidationErrors('slug');
});

it('rejects monitors of other organizations', function (): void {
    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}", ['monitor_ids' => [Monitor::factory()->create()->id]])
        ->assertUnprocessable();
});

it('cannot update status pages of other organizations', function (): void {
    ($this->api)()->putJson('/api/v1/status-pages/'.StatusPage::factory()->create()->id, ['title' => 'Mine'])->assertNotFound();
});

it('requires the status-pages.manage permission', function (): void {
    ($this->api)(MonitoringFixtures::member($this->organization))
        ->putJson("/api/v1/status-pages/{$this->page->id}", ['title' => 'Nope'])
        ->assertForbidden();
});
