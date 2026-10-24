<?php

namespace Features\Monitoring\GetNotificationChannels\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\NotificationChannelResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Notification channels')]
class GetNotificationChannelsController
{
    /**
     * List the organization's notification channels.
     *
     * Credentials are masked. `monitors_count` is the number of monitors that
     * picked the channel.
     */
    public function __invoke(GetNotificationChannelsHandler $handler): JsonResource
    {
        $channels = $handler(
            command: new GetNotificationChannels(
                organization: TenantContext::getOrganization(),
            )
        );

        return NotificationChannelResource::collection($channels)->additional([
            'status' => 'success',
            'message' => __('Notification channels fetched successfully'),
        ]);
    }
}
