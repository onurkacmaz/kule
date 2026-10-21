<?php

namespace Features\Monitoring\AcknowledgeIncident\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\IncidentResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Http\ApiError;
use Infrastructure\Tenant\TenantContext;
use InvalidArgumentException;

#[Group('Incidents')]
class AcknowledgeIncidentController
{
    /**
     * Acknowledge an open incident.
     *
     * Tells the team (and webhook subscribers of `incident.acknowledged`)
     * that someone is working on it.
     */
    public function __invoke(AcknowledgeIncidentRequest $request, string $incidentId, AcknowledgeIncidentHandler $handler): JsonResource|JsonResponse
    {
        try {
            $incident = $handler(
                command: new AcknowledgeIncident(
                    organization: TenantContext::getOrganization(),
                    incidentId: $incidentId,
                    user: $request->user(),
                    note: $request->validated('note'),
                )
            );
        } catch (InvalidArgumentException $e) {
            return ApiError::fromException($e, 422);
        }

        return (new IncidentResource($incident))->additional([
            'status' => 'success',
            'message' => __('Incident acknowledged successfully'),
        ]);
    }
}
