<?php

namespace Features\Monitoring\GetOnCallIcalLink\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Infrastructure\Tenant\TenantContext;

#[Group('On-call schedules')]
class GetOnCallIcalLinkController
{
    /**
     * Show the current calendar subscription URL of an on-call schedule, if one exists.
     */
    public function __invoke(string $onCallScheduleId, GetOnCallIcalLinkHandler $handler): JsonResponse
    {
        $url = $handler(new GetOnCallIcalLink(TenantContext::getOrganization(), $onCallScheduleId));

        return response()->json(['data' => ['url' => $url]]);
    }
}
