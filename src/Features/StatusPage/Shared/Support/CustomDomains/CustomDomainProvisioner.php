<?php

namespace Features\StatusPage\Shared\Support\CustomDomains;

/**
 * Has the hosting provider route a custom domain to the frontend and issue
 * its certificate.
 */
interface CustomDomainProvisioner
{
    /**
     * @throws ProvisioningException
     */
    public function create(string $domain): ProvisionedDomain;

    /**
     * The domain at the provider, or null when it no longer exists there.
     *
     * @throws ProvisioningException
     */
    public function find(string $id): ?ProvisionedDomain;

    /**
     * Remove the domain; removing a domain that is already gone succeeds.
     *
     * @throws ProvisioningException
     */
    public function delete(string $id): void;
}
