<?php

namespace Features\Monitoring\UpdateNotificationChannel\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\NotificationChannelResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Http\ApiError;
use Infrastructure\Tenant\TenantContext;
use InvalidArgumentException;

#[Group('Notification channels')]
class UpdateNotificationChannelController
{
    /**
     * Update a notification channel.
     *
     * The type cannot change. `config` may be partial: keys it leaves out,
     * such as credentials that are only shown masked, are kept.
     */
    public function __invoke(UpdateNotificationChannelRequest $request, string $notificationChannelId, UpdateNotificationChannelHandler $handler): JsonResource|JsonResponse
    {
        try {
            $channel = $handler(
                command: new UpdateNotificationChannel(
                    organization: TenantContext::getOrganization(),
                    channelId: $notificationChannelId,
                    data: $request->validated(),
                )
            );
        } catch (InvalidArgumentException $e) {
            return ApiError::make($e->getMessage(), 402, ['upgrade_required' => true]);
        }

        return (new NotificationChannelResource($channel))->additional([
            'status' => 'success',
            'message' => __('Notification channel updated successfully'),
        ]);
    }
}
