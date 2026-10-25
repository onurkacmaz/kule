<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Enums\NotificationChannelType;

/**
 * Turns off the channels whose type the plan no longer includes, and turns
 * them back on when the plan includes it again. Channels the team turned
 * off stay off.
 */
class NotificationChannelPlanReconciler
{
    /**
     * @return array{disabled: int, enabled: int}
     */
    public function reconcile(Organization $organization): array
    {
        $advanced = array_values(array_map(
            fn (NotificationChannelType $type) => $type->value,
            array_filter(NotificationChannelType::cases(), fn (NotificationChannelType $type) => $type->isAdvanced()),
        ));

        $query = fn () => NotificationChannel::query()->forOrganization($organization->id)->whereIn('type', $advanced);

        if ((new MonitoringLimits($organization))->hasFeature(MonitoringLimits::FEATURE_ADVANCED_ALERT_CHANNELS)) {
            $enabled = $query()->where('disabled_reason', NotificationChannel::DISABLED_BY_PLAN)
                ->update(['is_enabled' => true, 'disabled_reason' => null]);

            return ['disabled' => 0, 'enabled' => $enabled];
        }

        $disabled = $query()->where('is_enabled', true)
            ->update(['is_enabled' => false, 'disabled_reason' => NotificationChannel::DISABLED_BY_PLAN]);

        return ['disabled' => $disabled, 'enabled' => 0];
    }
}
