<?php

use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Enums\CustomDomainStatus;
use Features\StatusPage\Shared\Tests\Support\CustomDomainFakes;
use Features\Subscription\Infrastructure\Eloquent\Models\Plan;
use Features\Subscription\Infrastructure\Eloquent\Models\Subscription;
use Features\Subscription\Shared\Events\OrganizationSubscriptionChanged;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->fakes = CustomDomainFakes::install();
    [, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->page = StatusPage::factory()->forOrganization($this->organization)->create();
    $this->page->forceFill([
        'custom_domain' => 'status.acme.com',
        'custom_domain_status' => CustomDomainStatus::ACTIVE,
        'custom_domain_token' => 'secret-token',
        'custom_domain_provider_id' => 'cloud-status.acme.com',
    ])->save();
    $this->fakes->provisioner->create('status.acme.com');

    $this->switchTo = function (string $slug): void {
        $plan = Plan::query()->where('slug', $slug)->firstOrFail();
        Subscription::query()->where('organization_id', $this->organization->id)->update(['plan_id' => $plan->id]);
        event(new OrganizationSubscriptionChanged($this->organization->fresh(), $plan));
    };
});

it('suspends the custom domains after a downgrade and releases them at the provider', function (): void {
    ($this->switchTo)('free');

    expect($this->page->fresh())
        ->custom_domain->toBe('status.acme.com')
        ->custom_domain_status->toBe(CustomDomainStatus::SUSPENDED)
        ->custom_domain_provider_id->toBeNull()
        ->and($this->fakes->provisioner->deleted)->toBe(['cloud-status.acme.com']);
});

it('brings suspended domains back after an upgrade', function (): void {
    ($this->switchTo)('free');
    // The ownership record is still in place.
    $this->fakes->dns->txt['_kule-challenge.status.acme.com'] = ['secret-token'];

    ($this->switchTo)('pro-yearly');

    expect($this->page->fresh()->custom_domain_status)->toBe(CustomDomainStatus::ACTIVE);
});

it('leaves the domains alone when the plan keeps the feature', function (): void {
    ($this->switchTo)('pro-yearly');

    expect($this->page->fresh()->custom_domain_status)->toBe(CustomDomainStatus::ACTIVE)
        ->and($this->fakes->provisioner->deleted)->toBe([]);
});
