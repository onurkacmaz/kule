<?php

namespace Features\Monitoring\DeleteEscalationPolicy\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\EscalationPolicy;
use Features\Monitoring\Shared\Support\EscalationPolicyEditor;

class DeleteEscalationPolicyHandler
{
    public function __construct(
        private readonly EscalationPolicyEditor $editor
    ) {}

    public function __invoke(DeleteEscalationPolicy $command): void
    {
        /** @var EscalationPolicy $model */
        $model = EscalationPolicy::query()->forOrganization($command->organization->id)->findOrFail($command->id);

        $this->editor->delete($model);
    }
}
