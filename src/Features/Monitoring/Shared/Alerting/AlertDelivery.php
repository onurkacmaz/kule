<?php

namespace Features\Monitoring\Shared\Alerting;

use App\Models\Organization;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Illuminate\Support\Str;

/**
 * Delivers one alert through one channel and records the outcome on the
 * channel, so the team can see a channel that stopped working.
 */
class AlertDelivery
{
    public function __construct(
        private readonly AlertPresenter $presenter,
        private readonly ChannelDrivers $drivers,
    ) {}

    /**
     * @throws ChannelDeliveryFailed
     */
    public function deliver(NotificationChannel $channel, Alert $alert): void
    {
        $organization = Organization::query()->find($channel->organization_id);

        if (! $organization) {
            return;
        }

        if ($channel->type->isAdvanced() && ! (new MonitoringLimits($organization))->hasFeature(MonitoringLimits::FEATURE_ADVANCED_ALERT_CHANNELS)) {
            throw new ChannelDeliveryFailed('This channel type is not included in your plan.');
        }

        $message = $this->presenter->present($alert, (new OrganizationPreferences($organization))->locale());

        try {
            $this->drivers->for($channel->type)->send($channel, $message);
        } catch (ChannelDeliveryFailed $exception) {
            $this->record($channel, 'failed', $exception->getMessage());

            throw $exception;
        }

        $this->record($channel, 'success', null);
    }

    private function record(NotificationChannel $channel, string $status, ?string $error): void
    {
        $channel->forceFill([
            'last_delivery_at' => now(),
            'last_delivery_status' => $status,
            'last_delivery_error' => $error === null ? null : Str::limit($error, 495),
        ])->saveQuietly();
    }
}
