<?php

namespace Features\Monitoring\AcknowledgeIncident\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Shared\Events\IncidentAcknowledged;
use InvalidArgumentException;

class AcknowledgeIncidentHandler
{
    /**
     * @throws InvalidArgumentException
     */
    public function __invoke(AcknowledgeIncident $command): Incident
    {
        /** @var Incident $incident */
        $incident = Incident::query()
            ->forOrganization($command->organization->id)
            ->with('monitor')
            ->findOrFail($command->incidentId);

        if (! $incident->isOpen()) {
            throw new InvalidArgumentException('Only open incidents can be acknowledged.', 422);
        }

        if ($incident->acknowledged_at !== null) {
            throw new InvalidArgumentException('The incident has already been acknowledged.', 409);
        }

        $incident->forceFill([
            'acknowledged_by' => $command->user->id,
            'acknowledged_at' => now(),
            'acknowledgement_note' => $command->note,
        ])->save();

        event(new IncidentAcknowledged($incident, $command->user));

        return $incident;
    }
}
