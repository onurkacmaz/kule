<?php

namespace Features\Monitoring\CreateEscalationPolicy\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\EscalationPolicyResource;
use Illuminate\Http\JsonResponse;
use Infrastructure\Tenant\TenantContext;
use Symfony\Component\HttpFoundation\Response;

#[Group('Escalation policies')]
class CreateEscalationPolicyController
{
    /**
     * Create a escalation policy.
     */
    public function __invoke(CreateEscalationPolicyRequest $request, CreateEscalationPolicyHandler $handler): JsonResponse
    {
        return (new EscalationPolicyResource($handler(new CreateEscalationPolicy(TenantContext::getOrganization(), $request->user(), $request->validated()))))->additional([
            'status' => 'success',
            'message' => __('Escalation policy created successfully'),
        ])->response()->setStatusCode(Response::HTTP_CREATED);
    }
}
