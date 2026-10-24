<?php

namespace Features\Monitoring\PublishPostmortem\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\IncidentResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Http\ApiError;
use Infrastructure\Tenant\TenantContext;
use InvalidArgumentException;

#[Group('Incidents')]
class PublishPostmortemController
{
    /**
     * Write the postmortem of an incident.
     *
     * The root cause and what was done about it, in Markdown. With
     * `published`, it is shown with the incident on the public status pages;
     * only resolved incidents can publish one (`409` otherwise).
     */
    public function __invoke(PublishPostmortemRequest $request, string $incidentId, PublishPostmortemHandler $handler): JsonResource|JsonResponse
    {
        try {
            $incident = $handler(new PublishPostmortem(
                organization: TenantContext::getOrganization(),
                incidentId: $incidentId,
                postmortem: $request->validated('postmortem'),
                published: $request->boolean('published'),
            ));
        } catch (InvalidArgumentException $e) {
            return ApiError::make($e->getMessage(), 409);
        }

        return (new IncidentResource($incident))->additional([
            'status' => 'success',
            'message' => __('Postmortem saved successfully'),
        ]);
    }
}
