<?php

namespace Features\Monitoring\UpdateEscalationPolicy\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\EscalationPolicy;
use Features\Monitoring\Shared\Support\EscalationPolicyEditor;
use Illuminate\Validation\ValidationException;

class UpdateEscalationPolicyHandler
{
    public function __construct(
        private readonly EscalationPolicyEditor $editor
    ) {}

    /**
     * @throws ValidationException
     */
    public function __invoke(UpdateEscalationPolicy $command): EscalationPolicy
    {
        /** @var EscalationPolicy $model */
        $model = EscalationPolicy::query()->forOrganization($command->organization->id)->findOrFail($command->id);

        return $this->editor->save($command->organization, $model, $command->data);
    }
}
