<?php

namespace Features\Monitoring\GetEscalationPolicy\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\EscalationPolicyResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Escalation policies')]
class GetEscalationPolicyController
{
    /**
     * Get a escalation policy.
     */
    public function __invoke(string $escalationPolicyId, GetEscalationPolicyHandler $handler): JsonResource
    {
        return (new EscalationPolicyResource($handler(new GetEscalationPolicy(TenantContext::getOrganization(), $escalationPolicyId))))->additional([
            'status' => 'success',
            'message' => __('Escalation policy fetched successfully'),
        ]);
    }
}
