<?php

use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Enums\CustomDomainStatus;
use Features\StatusPage\Shared\Support\CustomDomains\CustomDomainProvisioner;
use Features\StatusPage\Shared\Tests\Support\CustomDomainFakes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->fakes = CustomDomainFakes::install();
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->page = StatusPage::factory()->forOrganization($this->organization)->create(['slug' => 'acme']);
    $this->page->forceFill([
        'custom_domain' => 'status.acme.com',
        'custom_domain_status' => CustomDomainStatus::PENDING,
        'custom_domain_token' => 'secret-token',
        'custom_domain_requested_at' => now(),
    ])->save();
    $this->verify = fn () => $this->actingAs($this->owner, 'sanctum')
        ->withHeader('X-Organization-Id', $this->organization->id)
        ->postJson("/api/v1/status-pages/{$this->page->id}/domain/verify");
});

it('waits for the ownership record', function (): void {
    $this->fakes->dns->txt['_kule-challenge.status.acme.com'] = ['someone-else'];

    ($this->verify)()
        ->assertOk()
        ->assertJsonPath('data.custom_domain.status', 'pending')
        ->assertJsonPath('data.custom_domain.error', 'The ownership TXT record was not found yet.');

    expect($this->fakes->provisioner->domains)->toBe([])
        ->and($this->page->fresh()->custom_domain_checked_at)->not->toBeNull();
});

it('activates the domain once the ownership is proven and the provider is ready', function (): void {
    $this->fakes->dns->txt['_kule-challenge.status.acme.com'] = ['secret-token'];

    ($this->verify)()
        ->assertOk()
        ->assertJsonPath('data.custom_domain.status', 'active')
        ->assertJsonPath('data.custom_domain.error', null)
        ->assertJsonPath('data.public_url', 'https://status.acme.com');

    expect($this->page->fresh())
        ->custom_domain_provider_id->toBe('cloud-status.acme.com')
        ->custom_domain_verified_at->not->toBeNull();
});

it('shows the provider\'s records while it sets the domain up', function (): void {
    $this->fakes->dns->txt['_kule-challenge.status.acme.com'] = ['secret-token'];
    $this->fakes->provisioner->readyOnCreate = false;

    ($this->verify)()
        ->assertOk()
        ->assertJsonPath('data.custom_domain.status', 'provisioning')
        ->assertJsonPath('data.custom_domain.dns_records.2.name', '_acme-challenge.status.acme.com')
        ->assertJsonPath('data.custom_domain.dns_records.2.purpose', 'provider');

    $this->fakes->provisioner->markReady('cloud-status.acme.com');

    ($this->verify)()->assertJsonPath('data.custom_domain.status', 'active');
});

it('fails a domain whose records do not show up in time, and tries it again on request', function (): void {
    $this->page->forceFill(['custom_domain_requested_at' => now()->subHours(73)])->save();

    ($this->verify)()
        ->assertJsonPath('data.custom_domain.status', 'failed')
        ->assertJsonPath('data.custom_domain.error', 'The ownership TXT record was not found in time.');

    $this->fakes->dns->txt['_kule-challenge.status.acme.com'] = ['secret-token'];

    ($this->verify)()->assertJsonPath('data.custom_domain.status', 'active');
});

it('fails and releases a domain the provider could not verify', function (): void {
    $this->fakes->dns->txt['_kule-challenge.status.acme.com'] = ['secret-token'];
    $this->fakes->provisioner->readyOnCreate = false;
    ($this->verify)()->assertJsonPath('data.custom_domain.status', 'provisioning');

    $this->fakes->provisioner->markFailed('cloud-status.acme.com');

    ($this->verify)()->assertJsonPath('data.custom_domain.status', 'failed');

    expect($this->fakes->provisioner->deleted)->toBe(['cloud-status.acme.com'])
        ->and($this->page->fresh()->custom_domain_provider_id)->toBeNull();
});

it('keeps trying when the provider cannot be reached', function (): void {
    $this->fakes->dns->txt['_kule-challenge.status.acme.com'] = ['secret-token'];
    $this->fakes->provisioner->unreachable = true;

    ($this->verify)()
        ->assertOk()
        ->assertJsonPath('data.custom_domain.status', 'provisioning')
        ->assertJsonPath('data.custom_domain.error', 'The domain could not be set up yet. It is tried again automatically.');
});

it('answers 404 for pages without a custom domain', function (): void {
    $page = StatusPage::factory()->forOrganization($this->organization)->create();

    $this->actingAs($this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id)
        ->postJson("/api/v1/status-pages/{$page->id}/domain/verify")
        ->assertNotFound();
});

it('is throttled', function (): void {
    foreach (range(1, 6) as $attempt) {
        ($this->verify)()->assertOk();
    }

    ($this->verify)()->assertTooManyRequests();
});

it('queues the checks of the domains waiting for their records', function (): void {
    $this->fakes->dns->txt['_kule-challenge.status.acme.com'] = ['secret-token'];
    $active = StatusPage::factory()->create(['slug' => 'active']);
    $active->forceFill(['custom_domain' => 'status.active.com', 'custom_domain_status' => CustomDomainStatus::ACTIVE])->save();

    $this->artisan('status-pages:check-domains')->expectsOutput('Queued 1 custom domain check(s).')->assertSuccessful();

    expect($this->page->fresh()->custom_domain_status)->toBe(CustomDomainStatus::ACTIVE);
});

it('activates the domain at once when the infrastructure routes it by itself', function (): void {
    config(['status_pages.custom_domains.provisioner' => 'none']);
    app()->forgetInstance(CustomDomainProvisioner::class);
    $this->fakes->dns->txt['_kule-challenge.status.acme.com'] = ['secret-token'];

    ($this->verify)()->assertJsonPath('data.custom_domain.status', 'active');

    expect($this->page->fresh()->custom_domain_provider_id)->toBe('status.acme.com');
});
