<?php

namespace Features\Monitoring\GetEscalationPolicies\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\EscalationPolicyResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Escalation policies')]
class GetEscalationPoliciesController
{
    /**
     * List the organization's escalation policies.
     */
    public function __invoke(GetEscalationPoliciesHandler $handler): JsonResource
    {
        return EscalationPolicyResource::collection($handler(new GetEscalationPolicies(TenantContext::getOrganization())))->additional([
            'status' => 'success',
            'message' => __('Escalation policies fetched successfully'),
        ]);
    }
}
