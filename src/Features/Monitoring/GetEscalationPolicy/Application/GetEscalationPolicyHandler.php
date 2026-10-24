<?php

namespace Features\Monitoring\GetEscalationPolicy\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\EscalationPolicy;

class GetEscalationPolicyHandler
{
    public function __invoke(GetEscalationPolicy $command): EscalationPolicy
    {
        /** @var EscalationPolicy */
        return EscalationPolicy::query()->forOrganization($command->organization->id)->withCount('monitors')->findOrFail($command->id);
    }
}
