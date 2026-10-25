<?php

namespace Features\Monitoring\PublishPostmortem\Application;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use InvalidArgumentException;

class PublishPostmortemHandler
{
    /**
     * @throws InvalidArgumentException when publishing the postmortem of an open incident
     */
    public function __invoke(PublishPostmortem $command): Incident
    {
        /** @var Incident $incident */
        $incident = Incident::query()->forOrganization($command->organization->id)->findOrFail($command->incidentId);

        $postmortem = $command->postmortem === null || trim($command->postmortem) === '' ? null : $command->postmortem;
        $published = $command->published && $postmortem !== null;

        if ($published && $incident->isOpen()) {
            throw new InvalidArgumentException('A postmortem can be published once the incident is resolved.');
        }

        $incident->forceFill([
            'postmortem' => $postmortem,
            'postmortem_published_at' => $published ? ($incident->postmortem_published_at ?? now()) : null,
        ])->save();

        return $incident->fresh(['monitor', 'updates']);
    }
}
