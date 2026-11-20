<?php

use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Enums\CustomDomainStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config(['status_pages.custom_domains.tls_ask_token' => 'ask-secret']);
    [, $organization] = MonitoringFixtures::organization('pro-monthly');

    $this->domainWith = function (CustomDomainStatus $status, string $domain = 'status.acme.com') use ($organization): void {
        StatusPage::factory()->forOrganization($organization)->create()
            ->forceFill(['custom_domain' => $domain, 'custom_domain_status' => $status])->save();
    };

    $this->ask = fn (string $domain, ?string $token = 'ask-secret') => $this->get('/internal/tls-allowed?'.http_build_query(array_filter([
        'domain' => $domain,
        'token' => $token,
    ])));
});

it('allows a certificate for an active custom domain', function (): void {
    ($this->domainWith)(CustomDomainStatus::ACTIVE);

    ($this->ask)('status.acme.com')->assertOk();
});

it('allows a certificate for a custom domain being provisioned', function (): void {
    ($this->domainWith)(CustomDomainStatus::PROVISIONING);

    ($this->ask)('status.acme.com')->assertOk();
});

it('denies every other state and unknown domains', function (CustomDomainStatus $status): void {
    ($this->domainWith)($status);

    ($this->ask)('status.acme.com')->assertNotFound();
})->with([CustomDomainStatus::PENDING, CustomDomainStatus::FAILED, CustomDomainStatus::SUSPENDED]);

it('denies a domain that no status page uses', function (): void {
    ($this->domainWith)(CustomDomainStatus::ACTIVE);

    ($this->ask)('evil.example.com')->assertNotFound();
});

it('denies an empty domain', function (): void {
    $this->get('/internal/tls-allowed?token=ask-secret')->assertNotFound();
});

it('refuses a missing or wrong token', function (): void {
    ($this->domainWith)(CustomDomainStatus::ACTIVE);

    ($this->ask)('status.acme.com', null)->assertForbidden();
    ($this->ask)('status.acme.com', 'wrong')->assertForbidden();
});

it('refuses everything when no token is configured', function (): void {
    config(['status_pages.custom_domains.tls_ask_token' => null]);
    ($this->domainWith)(CustomDomainStatus::ACTIVE);

    $this->get('/internal/tls-allowed?domain=status.acme.com')->assertForbidden();
});

it('normalises case, port and trailing dot', function (): void {
    ($this->domainWith)(CustomDomainStatus::ACTIVE);

    ($this->ask)('STATUS.Acme.com.')->assertOk();
    ($this->ask)('status.acme.com:443')->assertOk();
});
