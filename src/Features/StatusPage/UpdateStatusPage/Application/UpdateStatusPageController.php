<?php

namespace Features\StatusPage\UpdateStatusPage\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\StatusPage\Shared\Resources\StatusPageResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Http\ApiError;
use Infrastructure\Tenant\TenantContext;
use InvalidArgumentException;

#[Group('Status Pages')]
class UpdateStatusPageController
{
    /**
     * Update a status page.
     *
     * Sending `monitor_ids` replaces the monitors shown on the page.
     */
    public function __invoke(UpdateStatusPageRequest $request, string $statusPageId, UpdateStatusPageHandler $handler): JsonResource|JsonResponse
    {
        try {
            $page = $handler(
                command: new UpdateStatusPage(
                    organization: TenantContext::getOrganization(),
                    statusPageId: $statusPageId,
                    data: $request->validated(),
                )
            );
        } catch (InvalidArgumentException $e) {
            return ApiError::fromException($e, 422);
        }

        return (new StatusPageResource($page))->additional([
            'status' => 'success',
            'message' => __('Status page updated successfully'),
        ]);
    }
}
