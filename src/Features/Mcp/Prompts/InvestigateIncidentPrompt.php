<?php

namespace Features\Mcp\Prompts;

use App\Models\Organization;
use Laravel\Mcp\Server\Prompts\Argument;

final class InvestigateIncidentPrompt extends KulePrompt
{
    protected string $name = 'investigate_incident';

    protected string $title = 'Investigate incident';

    protected string $description = 'Trace one incident through its timeline, monitor stats and recent checks and explain what happened.';

    protected string $permission = 'incidents.read';

    public function arguments(): array
    {
        return [
            new Argument('incident_id', 'Identifier of the incident to investigate.', required: true),
        ];
    }

    protected function rules(): array
    {
        return [
            'incident_id' => ['required', 'uuid'],
        ];
    }

    protected function text(Organization $organization, array $arguments): string
    {
        $incidentId = (string) $arguments['incident_id'];

        return $this->render(<<<'TEXT'
Investigate incident {{incident_id}} for the connected Kule organization.
{{context}}

Steps:
1. Call get_incident with incident_id "{{incident_id}}" to read its status, monitor, timeline updates, duration and postmortem state.
2. Note the incident monitor_id, started_at and resolved_at. Call get_monitor for that monitor_id to see current status and statistics.
3. If monitor check access is available, call get_monitor_checks for the same monitor_id and get_monitor_uptime with days 1 to inspect outcomes around the incident window.
4. If report access is available, call get_incident_summary for the incident dates to check whether neighbouring monitors or incident causes show a wider pattern.
5. Explain: observed impact, start and recovery time, likely cause supported by evidence, gaps in the timeline, and immediate follow-ups. If the incident is still open, suggest an update and whether it needs acknowledgement.

Never invent check results, causes or timeline entries. Quote the evidence from tool results and label hypotheses as hypotheses.
TEXT, $organization, ['{{incident_id}}' => $incidentId]);
    }
}
