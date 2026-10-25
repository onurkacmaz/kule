<?php

namespace Features\Monitoring\Shared\Listeners;

use Features\Monitoring\Shared\Support\NotificationChannelPlanReconciler;
use Features\Monitoring\Shared\Support\PlanReconciler;
use Features\Subscription\Shared\Events\OrganizationSubscriptionChanged;

/**
 * Pauses the monitors a new plan no longer covers, raises intervals below its
 * minimum and turns off the notification channels it does not include.
 */
class ReconcileMonitorsWithPlan
{
    public function __construct(
        private readonly PlanReconciler $reconciler,
        private readonly NotificationChannelPlanReconciler $channels,
    ) {}

    public function handle(OrganizationSubscriptionChanged $event): void
    {
        $this->reconciler->reconcile($event->organization);
        $this->channels->reconcile($event->organization);
    }
}
