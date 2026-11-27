<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Organization;
use Features\Audit\Infrastructure\Support\AuditLogger;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\MonitorType;
use Illuminate\Support\Collection;

/**
 * Brings an organization's monitors in line with its plan, e.g. after a
 * downgrade. Nothing is deleted: monitors the plan no longer covers are paused
 * (the most recent ones first), and intervals below the plan's minimum are
 * raised to it.
 */
class PlanReconciler
{
    public function __construct(
        private readonly AuditLogger $auditLogger
    ) {}

    /**
     * @return array{paused: list<string>, intervals_raised: int}
     */
    public function reconcile(Organization $organization): array
    {
        $limits = new MonitoringLimits($organization);

        /** @var Collection<int, Monitor> $active */
        $active = Monitor::query()
            ->forOrganization($organization->id)
            ->where('is_paused', false)
            ->oldest()
            ->orderBy('id')
            ->get();

        $paused = [];

        if (! $limits->hasFeature(MonitoringLimits::FEATURE_HEARTBEAT_MONITORS)) {
            foreach ($active->filter(fn (Monitor $monitor) => $monitor->isHeartbeat()) as $monitor) {
                $paused[] = $this->pause($monitor, 'Heartbeat monitors are not included in the plan.');
            }

            $active = $active->reject(fn (Monitor $monitor) => $monitor->isHeartbeat())->values();
        }

        if (! $limits->hasFeature(MonitoringLimits::FEATURE_BROWSER_CHECKS)) {
            foreach ($active->filter(fn (Monitor $monitor) => $monitor->isBrowser()) as $monitor) {
                $paused[] = $this->pause($monitor, 'Browser monitors are not included in the plan.');
            }

            $active = $active->reject(fn (Monitor $monitor) => $monitor->isBrowser())->values();
        }

        if (! $limits->hasFeature(MonitoringLimits::FEATURE_MULTI_STEP_CHECKS)) {
            foreach ($active->filter(fn (Monitor $monitor) => $monitor->isApiFlow()) as $monitor) {
                $paused[] = $this->pause($monitor, 'Multi-step API checks are not included in the plan.');
            }

            $active = $active->reject(fn (Monitor $monitor) => $monitor->isApiFlow())->values();
        }

        $maximum = $limits->limit('monitors');

        if ($maximum >= 0) {
            foreach ($active->slice($maximum) as $monitor) {
                $paused[] = $this->pause($monitor, "The plan allows {$maximum} monitors.");
            }
        }

        // Browser checks never run faster than their own floor, whatever the
        // plan's shortest interval is.
        $intervalsRaised = 0;
        $intervalsRaised += Monitor::query()
            ->forOrganization($organization->id)
            ->where('type', MonitorType::BROWSER->value)
            ->where('interval_seconds', '<', MonitorRules::BROWSER_MIN_INTERVAL_SECONDS)
            ->update(['interval_seconds' => MonitorRules::BROWSER_MIN_INTERVAL_SECONDS]);
        $intervalsRaised += Monitor::query()
            ->forOrganization($organization->id)
            ->where('type', '!=', MonitorType::BROWSER->value)
            ->where('interval_seconds', '<', $limits->minIntervalSeconds())
            ->update(['interval_seconds' => $limits->minIntervalSeconds()]);

        return ['paused' => $paused, 'intervals_raised' => $intervalsRaised];
    }

    /**
     * Why the organization's plan does not let this paused monitor run again,
     * or null when it does.
     */
    public function resumeRefusal(Organization $organization, Monitor $monitor): ?string
    {
        $limits = new MonitoringLimits($organization);

        if ($monitor->isHeartbeat() && ! $limits->hasFeature(MonitoringLimits::FEATURE_HEARTBEAT_MONITORS)) {
            return 'Heartbeat monitors are not included in your plan.';
        }

        if ($monitor->isBrowser() && ! $limits->hasFeature(MonitoringLimits::FEATURE_BROWSER_CHECKS)) {
            return 'Browser monitors are not included in your plan.';
        }

        if ($monitor->isApiFlow() && ! $limits->hasFeature(MonitoringLimits::FEATURE_MULTI_STEP_CHECKS)) {
            return 'Multi-step API checks are not included in your plan.';
        }

        $maximum = $limits->limit('monitors');
        $active = Monitor::query()->forOrganization($organization->id)->where('is_paused', false)->count();

        if ($maximum >= 0 && $active >= $maximum) {
            return "Your plan allows {$maximum} active monitors.";
        }

        return null;
    }

    private function pause(Monitor $monitor, string $reason): string
    {
        $monitor->forceFill(['is_paused' => true])->save();

        rescue(fn () => $this->auditLogger->action('monitor.paused_by_plan', $monitor, ['reason' => $reason], $monitor->organization_id));

        return $monitor->id;
    }
}
