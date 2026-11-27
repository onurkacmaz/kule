<?php

namespace Features\Monitoring\RotateOnCallIcalToken\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Support\IcalendarFeedUrl;
use Illuminate\Http\JsonResponse;
use Infrastructure\Tenant\TenantContext;

#[Group('On-call schedules')]
class RotateOnCallIcalTokenController
{
    /**
     * Rotate the secret calendar subscription URL for an on-call schedule.
     */
    public function __invoke(string $onCallScheduleId, RotateOnCallIcalTokenHandler $handler): JsonResponse
    {
        $token = $handler(new RotateOnCallIcalToken(TenantContext::getOrganization(), $onCallScheduleId));

        return response()->json([
            'data' => [
                'url' => IcalendarFeedUrl::for($token),
            ],
        ]);
    }
}
