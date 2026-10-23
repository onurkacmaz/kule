<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Enums\CustomDomainStatus;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Infrastructure\Eloquent\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config(['monitoring.status_page_cache_seconds' => 0]);
    [, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->page = StatusPage::factory()->forOrganization($this->organization)->create(['title' => 'Acme Status', 'slug' => 'acme']);
    $this->page->monitors()->attach(Monitor::factory()->forOrganization($this->organization)->up()->create(['name' => 'Website'])->id);
    $this->page->forceFill([
        'custom_domain' => 'status.acme.com',
        'custom_domain_status' => CustomDomainStatus::ACTIVE,
    ])->save();
});

it('shows the page on its custom domain without authentication', function (): void {
    $this->getJson('/api/v1/public/status-pages/domains/Status.Acme.com')
        ->assertOk()
        ->assertJsonPath('data.title', 'Acme Status')
        ->assertJsonPath('data.slug', 'acme')
        ->assertJsonPath('data.custom_domain', 'status.acme.com')
        ->assertJsonPath('data.monitors.0.name', 'Website');

    // The slug address names the domain too, e.g. for the canonical link.
    $this->getJson('/api/v1/public/status-pages/acme')->assertJsonPath('data.custom_domain', 'status.acme.com');
});

it('does not serve domains that are not active', function (CustomDomainStatus $status): void {
    $this->page->forceFill(['custom_domain_status' => $status])->save();

    $this->getJson('/api/v1/public/status-pages/domains/status.acme.com')->assertNotFound();
    $this->getJson('/api/v1/public/status-pages/acme')->assertOk()->assertJsonPath('data.custom_domain', null);
})->with([CustomDomainStatus::PENDING, CustomDomainStatus::PROVISIONING, CustomDomainStatus::FAILED, CustomDomainStatus::SUSPENDED]);

it('does not serve private pages', function (): void {
    $this->page->update(['is_public' => false]);

    $this->getJson('/api/v1/public/status-pages/domains/status.acme.com')->assertNotFound();
});

it('stops serving the domain when the plan no longer includes it', function (): void {
    Subscription::query()->where('organization_id', $this->organization->id)
        ->update(['plan_id' => Plan::query()->where('slug', 'free')->value('id')]);

    $this->getJson('/api/v1/public/status-pages/domains/status.acme.com')->assertNotFound();
});

it('answers 404 for unknown domains', function (): void {
    $this->getJson('/api/v1/public/status-pages/domains/status.unknown.com')->assertNotFound();
});
