<?php

namespace Features\StatusPage\Shared\Support\CustomDomains;

/**
 * Custom domains served by our own Caddy: nothing is registered anywhere.
 * Caddy asks the API whether it may issue a certificate for a host (the
 * `ask` endpoint) and does so on the first request. A domain is ready once
 * its CNAME points at our target; the certificate follows by itself.
 *
 * The provider id is the domain name, so ids left over from the Laravel
 * Cloud provisioner are harmless.
 */
final class CaddyProvisioner implements CustomDomainProvisioner
{
    public function __construct(
        private readonly DnsResolver $dns,
        private readonly string $cnameTarget,
    ) {}

    public function create(string $domain): ProvisionedDomain
    {
        return $this->describe($domain);
    }

    public function find(string $id): ?ProvisionedDomain
    {
        return $this->describe($id);
    }

    public function delete(string $id): void
    {
        //
    }

    private function describe(string $domain): ProvisionedDomain
    {
        $target = rtrim(strtolower(trim($this->cnameTarget)), '.');

        return new ProvisionedDomain(
            id: $domain,
            ready: $target !== '' && in_array($target, $this->dns->cname($domain), true),
        );
    }
}
