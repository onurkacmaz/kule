<?php

namespace Features\Monitoring\UpdateOnCallSchedule\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;
use Features\Monitoring\Shared\Support\OnCallScheduleEditor;
use Illuminate\Validation\ValidationException;

class UpdateOnCallScheduleHandler
{
    public function __construct(
        private readonly OnCallScheduleEditor $editor
    ) {}

    /**
     * @throws ValidationException
     */
    public function __invoke(UpdateOnCallSchedule $command): OnCallSchedule
    {
        /** @var OnCallSchedule $model */
        $model = OnCallSchedule::query()->forOrganization($command->organization->id)->findOrFail($command->id);

        return $this->editor->save($command->organization, $model, $command->data);
    }
}
