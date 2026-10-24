<?php

use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Enums\CustomDomainStatus;
use Features\StatusPage\Shared\Tests\Support\CustomDomainFakes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->fakes = CustomDomainFakes::install();
});

function pageWithDomain($organization): StatusPage
{
    $page = StatusPage::factory()->forOrganization($organization)->create(['slug' => 'acme']);
    $page->forceFill([
        'custom_domain' => 'status.acme.com',
        'custom_domain_status' => CustomDomainStatus::ACTIVE,
        'custom_domain_token' => 'secret-token',
        'custom_domain_provider_id' => 'cloud-status.acme.com',
    ])->save();

    return $page;
}

it('removes the custom domain on any plan and releases it at the provider', function (): void {
    [$owner, $organization] = MonitoringFixtures::organization('free');
    $page = pageWithDomain($organization);

    $this->actingAs($owner, 'sanctum')->withHeader('X-Organization-Id', $organization->id)
        ->deleteJson("/api/v1/status-pages/{$page->id}/domain")
        ->assertOk()
        ->assertJsonPath('data.custom_domain', null)
        ->assertJsonPath('data.public_url', rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/').'/status/acme');

    expect($this->fakes->provisioner->deleted)->toBe(['cloud-status.acme.com'])
        ->and($page->fresh()->custom_domain_token)->toBeNull();
});

it('frees the domain when the page is deleted', function (): void {
    [$owner, $organization] = MonitoringFixtures::organization('pro-monthly');
    $page = pageWithDomain($organization);

    $this->actingAs($owner, 'sanctum')->withHeader('X-Organization-Id', $organization->id)
        ->deleteJson("/api/v1/status-pages/{$page->id}")
        ->assertSuccessful();

    expect($this->fakes->provisioner->deleted)->toBe(['cloud-status.acme.com'])
        ->and(StatusPage::query()->withoutOrganization()->withTrashed()->find($page->id)->custom_domain)->toBeNull();

    // Another page can claim it now.
    $other = StatusPage::factory()->forOrganization($organization)->create();
    $this->actingAs($owner, 'sanctum')->withHeader('X-Organization-Id', $organization->id)
        ->putJson("/api/v1/status-pages/{$other->id}/domain", ['domain' => 'status.acme.com'])
        ->assertOk();
});

it('requires the status-pages.manage permission', function (): void {
    [, $organization] = MonitoringFixtures::organization('pro-monthly');
    $page = pageWithDomain($organization);

    $this->actingAs(MonitoringFixtures::member($organization), 'sanctum')->withHeader('X-Organization-Id', $organization->id)
        ->deleteJson("/api/v1/status-pages/{$page->id}/domain")
        ->assertForbidden();
});
