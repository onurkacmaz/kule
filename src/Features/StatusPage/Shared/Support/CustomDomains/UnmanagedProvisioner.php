<?php

namespace Features\StatusPage\Shared\Support\CustomDomains;

/**
 * For infrastructure that routes any domain pointed at it and issues its
 * certificate by itself (e.g. a reverse proxy with on-demand TLS): domains
 * are ready as soon as their ownership is proven.
 */
final class UnmanagedProvisioner implements CustomDomainProvisioner
{
    public function create(string $domain): ProvisionedDomain
    {
        return new ProvisionedDomain(id: $domain, ready: true);
    }

    public function find(string $id): ?ProvisionedDomain
    {
        return new ProvisionedDomain(id: $id, ready: true);
    }

    public function delete(string $id): void
    {
        //
    }
}
