<?php

namespace Features\StatusPage\Shared\Enums;

enum CustomDomainStatus: string
{
    /** Waiting for the ownership TXT record. */
    case PENDING = 'pending';

    /** Ownership is proven; the hosting provider sets up routing and the certificate. */
    case PROVISIONING = 'provisioning';

    /** The page is served on the domain. */
    case ACTIVE = 'active';

    /** The DNS records did not show up in time, or the provider refused the domain. */
    case FAILED = 'failed';

    /** The plan no longer includes custom domains. */
    case SUSPENDED = 'suspended';

    /**
     * Whether the domain still waits for DNS changes and is checked in the background.
     */
    public function isInProgress(): bool
    {
        return $this === self::PENDING || $this === self::PROVISIONING;
    }
}
