<?php

namespace Features\Monitoring\CreateMonitor\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Enums\MonitorType;
use Features\Monitoring\Shared\Resources\MonitorResource;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Arr;
use Infrastructure\Http\ApiError;
use Infrastructure\Tenant\TenantContext;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

#[Group('Monitors')]
class CreateMonitorController
{
    /**
     * Create a monitor.
     *
     * HTTP monitors request `url` every `interval_seconds`. Heartbeat monitors
     * (`type=heartbeat`, Pro plans) expect a request on their heartbeat URL
     * instead. The minimum interval and the number of monitors depend on the
     * organization's plan. UDP checks without `udp_expect` are up when the
     * datagram can be sent and no ICMP error arrives; a reply is not required.
     */
    public function __invoke(CreateMonitorRequest $request, CreateMonitorHandler $handler): JsonResponse
    {
        try {
            $monitor = $handler(
                command: new CreateMonitor(
                    organization: TenantContext::getOrganization(),
                    creator: $request->user(),
                    type: MonitorType::from((string) $request->validated('type', MonitorType::HTTP->value)),
                    attributes: Arr::except($request->validated(), ['type']),
                )
            );
        } catch (InvalidArgumentException $e) {
            // The handler's code is the status: 402 needs an upgrade, 429 is a
            // plan limit (carrying what the limit was).
            $status = (int) $e->getCode();
            $status = $status >= 400 && $status < 600 ? $status : 402;

            $extra = ['upgrade_required' => true];

            if ($status === 429) {
                $summary = (new MonitoringLimits(TenantContext::getOrganization()))->summary('browser_monitors');
                $extra = [...$extra, 'resource' => 'browser_monitors', 'current' => $summary['current'], 'limit' => $summary['limit']];
            }

            return ApiError::make($e->getMessage(), $status, $extra);
        }

        return (new MonitorResource($monitor))->additional([
            'status' => 'success',
            'message' => __('Monitor created successfully'),
        ])->response()->setStatusCode(Response::HTTP_CREATED);
    }
}
