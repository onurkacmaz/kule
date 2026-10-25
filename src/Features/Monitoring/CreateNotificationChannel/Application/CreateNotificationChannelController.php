<?php

namespace Features\Monitoring\CreateNotificationChannel\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Enums\NotificationChannelType;
use Features\Monitoring\Shared\Resources\NotificationChannelResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Infrastructure\Http\ApiError;
use Infrastructure\Tenant\TenantContext;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

#[Group('Notification channels')]
class CreateNotificationChannelController
{
    /**
     * Create a notification channel.
     *
     * `type` is one of `email`, `slack`, `discord`, `teams`, `google_chat`,
     * `telegram`, `pagerduty`, `opsgenie` and `sms` (Twilio); `config` holds
     * what the type needs (`addresses`, `webhook_url`, `bot_token` and
     * `chat_id`, `routing_key`, `api_key` and `region`, or `account_sid`,
     * `auth_token`, `from` and `to`). PagerDuty, Opsgenie and SMS need a Pro
     * plan. Default channels (`is_default`) receive the alerts of every
     * monitor that picks no channel; `events` limits the alerts a channel
     * receives (all when null).
     */
    public function __invoke(CreateNotificationChannelRequest $request, CreateNotificationChannelHandler $handler): JsonResponse
    {
        try {
            $channel = $handler(
                command: new CreateNotificationChannel(
                    organization: TenantContext::getOrganization(),
                    creator: $request->user(),
                    type: NotificationChannelType::from((string) $request->validated('type')),
                    attributes: Arr::except($request->validated(), ['type']),
                )
            );
        } catch (InvalidArgumentException $e) {
            return ApiError::make($e->getMessage(), 402, ['upgrade_required' => true]);
        }

        return (new NotificationChannelResource($channel))->additional([
            'status' => 'success',
            'message' => __('Notification channel created successfully'),
        ])->response()->setStatusCode(Response::HTTP_CREATED);
    }
}
