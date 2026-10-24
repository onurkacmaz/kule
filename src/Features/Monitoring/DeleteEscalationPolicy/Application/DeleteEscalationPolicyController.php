<?php

namespace Features\Monitoring\DeleteEscalationPolicy\Application;

use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Response;
use Infrastructure\Tenant\TenantContext;

#[Group('Escalation policies')]
class DeleteEscalationPolicyController
{
    /**
     * Delete a escalation policy.
     */
    public function __invoke(string $escalationPolicyId, DeleteEscalationPolicyHandler $handler): Response
    {
        $handler(new DeleteEscalationPolicy(TenantContext::getOrganization(), $escalationPolicyId));

        return response()->noContent();
    }
}
