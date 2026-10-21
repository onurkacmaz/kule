<?php

namespace Features\Monitoring\Shared\Listeners;

use Features\Monitoring\Shared\Support\PlanReconciler;
use Features\Subscription\Shared\Events\OrganizationSubscriptionChanged;

/**
 * Pauses the monitors a new plan no longer covers and raises intervals below
 * its minimum.
 */
class ReconcileMonitorsWithPlan
{
    public function __construct(
        private readonly PlanReconciler $reconciler
    ) {}

    public function handle(OrganizationSubscriptionChanged $event): void
    {
        $this->reconciler->reconcile($event->organization);
    }
}
