<?php

namespace Features\Monitoring\CreateEscalationPolicy\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\EscalationPolicy;
use Features\Monitoring\Shared\Support\EscalationPolicyEditor;
use Illuminate\Validation\ValidationException;

class CreateEscalationPolicyHandler
{
    public function __construct(
        private readonly EscalationPolicyEditor $editor
    ) {}

    /**
     * @throws ValidationException
     */
    public function __invoke(CreateEscalationPolicy $command): EscalationPolicy
    {
        /** @var EscalationPolicy $model */
        $model = new EscalationPolicy;

        return $this->editor->save($command->organization, $model, $command->data, $command->creator->id);
    }
}
