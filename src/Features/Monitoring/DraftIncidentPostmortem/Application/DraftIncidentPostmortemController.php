<?php

namespace Features\Monitoring\DraftIncidentPostmortem\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Support\Ai\AiUnavailable;
use Features\Monitoring\Shared\Support\Ai\QuotaExceededException;
use Features\Monitoring\Shared\Support\MonitoringLimits;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Infrastructure\Http\ApiError;
use Infrastructure\Tenant\TenantContext;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

#[Group('Incidents')]
class DraftIncidentPostmortemController
{
    /**
     * Draft an incident summary and postmortem with AI.
     *
     * The draft is returned only; it is not stored until it is saved through
     * the postmortem endpoint.
     */
    public function __invoke(string $incidentId, DraftIncidentPostmortemHandler $handler): JsonResponse
    {
        if (empty((string) config('monitoring.ai.api_key', ''))) {
            return ApiError::make(__('AI drafts are not available.'), 404);
        }

        $organization = TenantContext::getOrganization();

        $limits = new MonitoringLimits($organization);
        if (! $limits->hasFeature(MonitoringLimits::FEATURE_AI_INCIDENT_SUMMARY)) {
            return ApiError::make(__('AI drafts are not included in your plan.'), 403);
        }

        try {
            $draft = $handler(new DraftIncidentPostmortem(
                organization: $organization,
                incidentId: $incidentId,
            ));
        } catch (QuotaExceededException $e) {
            return ApiError::make($e->getMessage(), 429);
        } catch (AiUnavailable $e) {
            Log::error('AI draft failed', ['error' => $e->getMessage()]);

            return ApiError::make(__('Unable to generate a draft right now.'), 502);
        } catch (InvalidArgumentException $e) {
            return ApiError::make($e->getMessage(), 403);
        } catch (ModelNotFoundException $e) {
            return ApiError::make(__('Incident not found.'), 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => __('Postmortem draft generated successfully'),
            'data' => [
                'summary' => $draft->summary,
                'postmortem' => $draft->postmortem,
            ],
        ], Response::HTTP_OK);
    }
}
