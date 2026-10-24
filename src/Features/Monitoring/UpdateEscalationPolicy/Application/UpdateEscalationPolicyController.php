<?php

namespace Features\Monitoring\UpdateEscalationPolicy\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Shared\Resources\EscalationPolicyResource;
use Illuminate\Http\Resources\Json\JsonResource;
use Infrastructure\Tenant\TenantContext;

#[Group('Escalation policies')]
class UpdateEscalationPolicyController
{
    /**
     * Update a escalation policy.
     */
    public function __invoke(UpdateEscalationPolicyRequest $request, string $escalationPolicyId, UpdateEscalationPolicyHandler $handler): JsonResource
    {
        return (new EscalationPolicyResource($handler(new UpdateEscalationPolicy(TenantContext::getOrganization(), $escalationPolicyId, $request->validated()))))->additional([
            'status' => 'success',
            'message' => __('Escalation policy updated successfully'),
        ]);
    }
}
