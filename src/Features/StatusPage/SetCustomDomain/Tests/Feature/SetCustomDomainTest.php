<?php

use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Tests\Support\CustomDomainFakes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'app.frontend_url' => 'https://app.kule.watch',
        'status_pages.custom_domains.cname_target' => 'domains.kule.watch',
        'status_pages.custom_domains.reserved' => ['kule.watch'],
    ]);
    $this->fakes = CustomDomainFakes::install();
    [$this->owner, $this->organization] = MonitoringFixtures::organization('pro-monthly');
    $this->page = StatusPage::factory()->forOrganization($this->organization)->create(['slug' => 'acme']);
    $this->api = fn ($user = null) => $this->actingAs($user ?? $this->owner, 'sanctum')->withHeader('X-Organization-Id', $this->organization->id);
});

it('sets a custom domain and lists the DNS records to create', function (): void {
    $response = ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}/domain", ['domain' => ' Status.Acme.COM. '])
        ->assertOk()
        ->assertJsonPath('data.custom_domain.domain', 'status.acme.com')
        ->assertJsonPath('data.custom_domain.status', 'pending')
        ->assertJsonPath('data.custom_domain.dns_records.0.type', 'TXT')
        ->assertJsonPath('data.custom_domain.dns_records.0.name', '_kule-challenge.status.acme.com')
        ->assertJsonPath('data.custom_domain.dns_records.0.purpose', 'ownership')
        ->assertJsonPath('data.custom_domain.dns_records.1.type', 'CNAME')
        ->assertJsonPath('data.custom_domain.dns_records.1.name', 'status.acme.com')
        ->assertJsonPath('data.custom_domain.dns_records.1.value', 'domains.kule.watch')
        // Not served on the domain before it is verified.
        ->assertJsonPath('data.public_url', 'https://app.kule.watch/status/acme');

    $token = $this->page->fresh()->custom_domain_token;
    expect($token)->toHaveLength(32)
        ->and($response->json('data.custom_domain.dns_records.0.value'))->toBe($token);
});

it('converts internationalized domains to punycode', function (): void {
    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}/domain", ['domain' => 'durum.örnek.com.tr'])
        ->assertOk()
        ->assertJsonPath('data.custom_domain.domain', 'durum.xn--rnek-4qa.com.tr');
});

it('refuses domains that cannot be claimed', function (string $domain): void {
    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}/domain", ['domain' => $domain])
        ->assertJsonValidationErrors('domain');
})->with([
    'apex domain' => 'acme.com',
    'not a hostname' => 'status_acme.com',
    'url' => 'https://status.acme.com',
    'ip address' => '10.0.0.1',
    'product domain' => 'acme.kule.watch',
    'frontend host' => 'app.kule.watch',
    'private name' => 'status.acme.local',
    'empty' => '',
]);

it('refuses a domain used by another page', function (): void {
    StatusPage::factory()->create(['custom_domain' => 'status.acme.com']);

    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}/domain", ['domain' => 'status.acme.com'])
        ->assertJsonValidationErrors('domain');
});

it('keeps the token when the same domain is set again', function (): void {
    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}/domain", ['domain' => 'status.acme.com'])->assertOk();
    $token = $this->page->fresh()->custom_domain_token;

    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}/domain", ['domain' => 'status.acme.com'])->assertOk();

    expect($this->page->fresh()->custom_domain_token)->toBe($token);
});

it('releases the previous domain at the provider when the domain changes', function (): void {
    $this->page->forceFill([
        'custom_domain' => 'status.acme.com',
        'custom_domain_status' => 'active',
        'custom_domain_token' => 'old-token',
        'custom_domain_provider_id' => 'cloud-status.acme.com',
    ])->save();

    ($this->api)()->putJson("/api/v1/status-pages/{$this->page->id}/domain", ['domain' => 'uptime.acme.com'])
        ->assertOk()
        ->assertJsonPath('data.custom_domain.domain', 'uptime.acme.com')
        ->assertJsonPath('data.custom_domain.status', 'pending');

    $page = $this->page->fresh();
    expect($this->fakes->provisioner->deleted)->toBe(['cloud-status.acme.com'])
        ->and($page->custom_domain_provider_id)->toBeNull()
        ->and($page->custom_domain_token)->not->toBe('old-token');
});

it('needs a plan with custom domains', function (): void {
    [$owner, $organization] = MonitoringFixtures::organization('free');
    $page = StatusPage::factory()->forOrganization($organization)->create();

    $this->actingAs($owner, 'sanctum')->withHeader('X-Organization-Id', $organization->id)
        ->putJson("/api/v1/status-pages/{$page->id}/domain", ['domain' => 'status.acme.com'])
        ->assertStatus(402)
        ->assertJsonPath('feature', 'status-page-custom-domain');

    expect($page->fresh()->custom_domain)->toBeNull();
});

it('cannot set the domain of another organization\'s page', function (): void {
    ($this->api)()->putJson('/api/v1/status-pages/'.StatusPage::factory()->create()->id.'/domain', ['domain' => 'status.acme.com'])
        ->assertNotFound();
});

it('requires the status-pages.manage permission', function (): void {
    ($this->api)(MonitoringFixtures::member($this->organization))
        ->putJson("/api/v1/status-pages/{$this->page->id}/domain", ['domain' => 'status.acme.com'])
        ->assertForbidden();
});
