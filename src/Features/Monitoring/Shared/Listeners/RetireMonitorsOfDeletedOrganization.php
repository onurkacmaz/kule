<?php

namespace Features\Monitoring\Shared\Listeners;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;

/**
 * Organizations are soft deleted (through the API or a GDPR erasure), which
 * does not cascade: stop checking their monitors.
 */
class RetireMonitorsOfDeletedOrganization
{
    public function handle(Organization $organization): void
    {
        Monitor::query()->forOrganization($organization->id)->delete();
    }
}
