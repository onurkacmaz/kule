<?php

namespace Features\StatusPage\CreateStatusPage\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\StatusPage\Shared\Resources\StatusPageResource;
use Illuminate\Http\JsonResponse;
use Infrastructure\Http\ApiError;
use Infrastructure\Tenant\TenantContext;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

#[Group('Status Pages')]
class CreateStatusPageController
{
    /**
     * Create a status page.
     *
     * `monitor_ids` lists the monitors shown on the page, in display order.
     * Custom `branding` requires a plan that includes it.
     */
    public function __invoke(CreateStatusPageRequest $request, CreateStatusPageHandler $handler): JsonResponse
    {
        try {
            $page = $handler(
                command: new CreateStatusPage(
                    organization: TenantContext::getOrganization(),
                    data: $request->validated(),
                )
            );
        } catch (InvalidArgumentException $e) {
            return ApiError::fromException($e, 422);
        }

        return (new StatusPageResource($page))->additional([
            'status' => 'success',
            'message' => __('Status page created successfully'),
        ])->response()->setStatusCode(Response::HTTP_CREATED);
    }
}
