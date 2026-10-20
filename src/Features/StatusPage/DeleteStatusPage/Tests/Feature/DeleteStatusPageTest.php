<?php

use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('deletes a status page and frees the plan quota', function (): void {
    $page = StatusPage::factory()->forOrganization($this->organization)->create(['slug' => 'acme']);

    ($this->api)()->deleteJson("/api/v1/status-pages/{$page->id}")->assertNoContent();

    expect($page->fresh()->trashed())->toBeTrue();
    $this->getJson('/api/v1/public/status-pages/acme')->assertNotFound();

    // The slug of a deleted page stays reserved, but the quota is free again.
    ($this->api)()->postJson('/api/v1/status-pages', ['title' => 'Again', 'slug' => 'acme'])->assertJsonValidationErrors('slug');
    ($this->api)()->postJson('/api/v1/status-pages', ['title' => 'New', 'slug' => 'acme-2'])->assertCreated();
});

it('cannot delete status pages of other organizations', function (): void {
    ($this->api)()->deleteJson('/api/v1/status-pages/'.StatusPage::factory()->create()->id)->assertNotFound();
});

it('requires the status-pages.manage permission', function (): void {
    $page = StatusPage::factory()->forOrganization($this->organization)->create();

    ($this->api)(MonitoringFixtures::member($this->organization))->deleteJson("/api/v1/status-pages/{$page->id}")->assertForbidden();
});
