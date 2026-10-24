<?php

namespace Features\Monitoring\CreateOnCallSchedule\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;
use Features\Monitoring\Shared\Support\OnCallScheduleEditor;
use Illuminate\Validation\ValidationException;

class CreateOnCallScheduleHandler
{
    public function __construct(
        private readonly OnCallScheduleEditor $editor
    ) {}

    /**
     * @throws ValidationException
     */
    public function __invoke(CreateOnCallSchedule $command): OnCallSchedule
    {
        /** @var OnCallSchedule $model */
        $model = new OnCallSchedule;

        return $this->editor->save($command->organization, $model, $command->data, $command->creator->id);
    }
}
