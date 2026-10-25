<?php

namespace Features\Monitoring\TestNotificationChannel\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Alerting\ChannelDeliveryFailed;
use Features\Monitoring\Shared\Resources\NotificationChannelResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Http\ApiError;
use Infrastructure\Tenant\TenantContext;

#[Group('Notification channels')]
class TestNotificationChannelController
{
    /**
     * Send a test alert through a notification channel.
     *
     * Answers `422` with the reason when the channel could not deliver it.
     * PagerDuty and Opsgenie tests open an incident and resolve it at once.
     * Limited to 6 tests per minute per channel.
     */
    public function __invoke(string $notificationChannelId, TestNotificationChannelHandler $handler): JsonResource|JsonResponse
    {
        try {
            $channel = $handler(
                command: new TestNotificationChannel(
                    organization: TenantContext::getOrganization(),
                    channelId: $notificationChannelId,
                )
            );
        } catch (ChannelDeliveryFailed $e) {
            return ApiError::make(__('The test notification could not be delivered: :reason', ['reason' => __($e->getMessage())]), 422);
        }

        return (new NotificationChannelResource($channel))->additional([
            'status' => 'success',
            'message' => __('Test notification sent'),
        ]);
    }
}
