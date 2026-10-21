<?php

namespace Features\Monitoring\Shared\Listeners;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Tenant\DeleteOrganization\Events\OrganizationDeleted;

/**
 * Organizations are soft deleted (through the API or a GDPR erasure), which
 * does not cascade: stop checking their monitors.
 */
class RetireMonitorsOfDeletedOrganization
{
    public function handle(OrganizationDeleted $event): void
    {
        Monitor::query()->forOrganization($event->organization->id)->delete();
    }
}
