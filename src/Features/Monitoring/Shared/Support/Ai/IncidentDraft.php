<?php

namespace Features\Monitoring\Shared\Support\Ai;

/**
 * The editable draft produced for an incident.
 */
final class IncidentDraft
{
    public function __construct(
        public string $summary,
        public string $postmortem,
    ) {}
}
