<?php

namespace Features\Monitoring\GetEscalationPolicies\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\EscalationPolicy;
use Illuminate\Database\Eloquent\Collection;

class GetEscalationPoliciesHandler
{
    /**
     * @return Collection<int, EscalationPolicy>
     */
    public function __invoke(GetEscalationPolicies $command): Collection
    {
        return EscalationPolicy::query()->forOrganization($command->organization->id)->withCount('monitors')->orderBy('name')->get();
    }
}
