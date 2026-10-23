<?php

namespace Features\StatusPage\Shared\Tests\Support;

use Features\StatusPage\Shared\Support\CustomDomains\CustomDomainProvisioner;
use Features\StatusPage\Shared\Support\CustomDomains\DnsResolver;
use Features\StatusPage\Shared\Support\CustomDomains\ProvisionedDomain;
use Features\StatusPage\Shared\Support\CustomDomains\ProvisioningException;

/**
 * In-memory DNS and hosting provider for the custom domain tests.
 */
final class CustomDomainFakes
{
    public static function install(): self
    {
        $fakes = new self;

        app()->instance(DnsResolver::class, $fakes->dns);
        app()->instance(CustomDomainProvisioner::class, $fakes->provisioner);

        return $fakes;
    }

    public readonly FakeDnsResolver $dns;

    public readonly FakeProvisioner $provisioner;

    public function __construct()
    {
        $this->dns = new FakeDnsResolver;
        $this->provisioner = new FakeProvisioner;
    }
}

final class FakeDnsResolver extends DnsResolver
{
    /**
     * @var array<string, list<string>>
     */
    public array $txt = [];

    public function txt(string $host): array
    {
        return $this->txt[$host] ?? [];
    }
}

final class FakeProvisioner implements CustomDomainProvisioner
{
    /**
     * @var array<string, ProvisionedDomain>
     */
    public array $domains = [];

    /**
     * @var list<string>
     */
    public array $deleted = [];

    /** Whether new domains are ready at once. */
    public bool $readyOnCreate = true;

    public bool $unreachable = false;

    public function create(string $domain): ProvisionedDomain
    {
        $this->guard();

        return $this->domains["cloud-{$domain}"] = new ProvisionedDomain(
            id: "cloud-{$domain}",
            ready: $this->readyOnCreate,
            records: $this->readyOnCreate ? [] : [['type' => 'CNAME', 'name' => "_acme-challenge.{$domain}", 'value' => 'dcv.example.net']],
        );
    }

    public function find(string $id): ?ProvisionedDomain
    {
        $this->guard();

        return $this->domains[$id] ?? null;
    }

    public function delete(string $id): void
    {
        $this->guard();

        unset($this->domains[$id]);
        $this->deleted[] = $id;
    }

    public function markReady(string $id): void
    {
        $this->domains[$id] = new ProvisionedDomain(id: $id, ready: true);
    }

    public function markFailed(string $id): void
    {
        $this->domains[$id] = new ProvisionedDomain(id: $id, ready: false, failed: true);
    }

    private function guard(): void
    {
        if ($this->unreachable) {
            throw new ProvisioningException('The hosting provider could not be reached.');
        }
    }
}
