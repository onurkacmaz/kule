<?php

namespace Features\Monitoring\AcknowledgeIncidentByLink\Application;

use Dedoc\Scramble\Attributes\Group;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Shared\Events\IncidentAcknowledged;
use Features\Monitoring\Shared\Support\AcknowledgementLink;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

#[Group('Incidents')]
class AcknowledgeIncidentByLinkController
{
    /**
     * Show (GET) or acknowledge (POST) the incident of an alert's acknowledgement link.
     *
     * Public: the link is signed and only works while the incident is open
     * and unacknowledged. POST takes an optional `name` of whoever takes it.
     *
     * @unauthenticated
     */
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $incident = AcknowledgementLink::incident($token);

        if (! $incident || ! $incident->monitor) {
            return response()->json(['status' => 'error', 'message' => __('This link is not valid.')], 404);
        }

        if ($request->isMethod('POST')) {
            $name = trim((string) $request->validate(['name' => ['sometimes', 'nullable', 'string', 'max:100']])['name'] ?? '');

            if ($incident->isOpen() && $incident->acknowledged_at === null) {
                $incident->forceFill([
                    'acknowledged_at' => now(),
                    'acknowledgement_note' => $name === ''
                        ? __('Acknowledged from an alert link.')
                        : __('Acknowledged from an alert link by :name.', ['name' => $name]),
                ])->save();

                event(new IncidentAcknowledged($incident, null));
            }
        }

        return response()->json(['status' => 'success', 'data' => $this->summary($incident->fresh(['monitor' => fn ($query) => $query->withoutOrganization(), 'acknowledger']))]);
    }

    private function summary(Incident $incident): array
    {
        return [
            'title' => $incident->title ?? $incident->monitor->name,
            'monitor_name' => $incident->monitor->name,
            'cause' => $incident->cause,
            'status' => $incident->status->value,
            'started_at' => $incident->started_at,
            'resolved_at' => $incident->resolved_at,
            'acknowledged_at' => $incident->acknowledged_at,
            'acknowledged_by_name' => $incident->acknowledger?->name,
            'acknowledgement_note' => $incident->acknowledgement_note,
            // Whether POST would acknowledge it now.
            'can_acknowledge' => $incident->isOpen() && $incident->acknowledged_at === null,
        ];
    }
}
