<?php

namespace Features\Monitoring\Shared\Listeners;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Tenant\DeleteOrganization\Events\OrganizationDeleted;

/**
 * Organizations are soft deleted (through the API or a GDPR erasure), which
 * does not cascade: stop checking their monitors, and forget the credentials
 * of their notification channels.
 */
class RetireMonitorsOfDeletedOrganization
{
    public function handle(OrganizationDeleted $event): void
    {
        Monitor::query()->forOrganization($event->organization->id)->delete();
        NotificationChannel::query()->forOrganization($event->organization->id)->delete();
    }
}
