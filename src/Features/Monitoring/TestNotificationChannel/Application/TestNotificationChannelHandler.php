<?php

namespace Features\Monitoring\TestNotificationChannel\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;
use Features\Monitoring\Shared\Alerting\Alert;
use Features\Monitoring\Shared\Alerting\AlertDelivery;
use Features\Monitoring\Shared\Alerting\ChannelDeliveryFailed;
use Features\Monitoring\Shared\Enums\AlertKind;
use Features\Monitoring\Shared\Support\OrganizationPreferences;
use Illuminate\Support\Str;

class TestNotificationChannelHandler
{
    public function __construct(
        private readonly AlertDelivery $delivery
    ) {}

    /**
     * Sends a test alert right away, so the team sees at once whether the
     * channel works.
     *
     * @throws ChannelDeliveryFailed
     */
    public function __invoke(TestNotificationChannel $command): NotificationChannel
    {
        /** @var NotificationChannel $channel */
        $channel = NotificationChannel::query()->forOrganization($command->organization->id)->findOrFail($command->channelId);

        $this->delivery->deliver($channel, new Alert(
            kind: AlertKind::TEST,
            organizationId: $channel->organization_id,
            monitorId: null,
            monitorName: null,
            target: null,
            incidentId: null,
            occurredAt: (new OrganizationPreferences($command->organization))->formatDateTime(now()),
            dedupKey: 'test:'.Str::uuid(),
        ));

        return $channel->fresh()->loadCount('monitors');
    }
}
