<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->api = fn () => $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('returns a status page with its monitors', function (): void {
    $page = StatusPage::factory()->forOrganization($this->organization)->create();
    $page->monitors()->attach(Monitor::factory()->forOrganization($this->organization)->create(['name' => 'API'])->id, ['sort_order' => 0]);

    ($this->api)()->getJson("/api/v1/status-pages/{$page->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $page->id)
        ->assertJsonPath('data.monitors.0.name', 'API');
});

it('does not reveal status pages of other organizations', function (): void {
    ($this->api)()->getJson('/api/v1/status-pages/'.StatusPage::factory()->create()->id)->assertNotFound();
});
