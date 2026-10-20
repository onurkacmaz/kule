<?php

use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

it('lists the organization status pages to members', function (): void {
    [, $organization] = MonitoringFixtures::organization();
    StatusPage::factory()->forOrganization($organization)->create(['title' => 'Public']);
    StatusPage::factory()->forOrganization($organization)->private()->create(['title' => 'Internal']);
    StatusPage::factory()->create();

    $this->actingAs(MonitoringFixtures::member($organization), 'sanctum')->withHeader('X-Organization-Id', $organization->id)
        ->getJson('/api/v1/status-pages')
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.title', 'Internal')
        ->assertJsonPath('data.0.is_public', false)
        ->assertJsonPath('data.1.title', 'Public')
        ->assertJsonPath('data.1.monitors', []);
});
