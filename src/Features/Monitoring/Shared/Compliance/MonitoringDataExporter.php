<?php

namespace Features\Monitoring\Shared\Compliance;

use App\Models\User;
use Features\Compliance\Shared\Contracts\ExportsUserData;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\IncidentUpdate;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Infrastructure\Eloquent\Models\NotificationChannel;

/**
 * Monitoring data linked to a user, added to the boilerplate's GDPR export
 * (export and download) as the "monitoring" section.
 */
final class MonitoringDataExporter implements ExportsUserData
{
    public function section(): string
    {
        return 'monitoring';
    }

    public function export(User $user): array
    {
        return [
            'monitors_created' => Monitor::query()->withoutOrganization()->withTrashed()
                ->where('created_by', $user->id)
                ->latest()
                ->get()
                ->map(fn (Monitor $monitor) => [
                    'id' => $monitor->id,
                    'organization_id' => $monitor->organization_id,
                    'name' => $monitor->name,
                    'url' => $monitor->url,
                    'created_at' => $monitor->created_at?->toIso8601String(),
                    'deleted_at' => $monitor->deleted_at?->toIso8601String(),
                ])->values()->all(),
            'incidents_acknowledged' => Incident::query()->withoutOrganization()
                ->where('acknowledged_by', $user->id)
                ->latest('acknowledged_at')
                ->get()
                ->map(fn (Incident $incident) => [
                    'id' => $incident->id,
                    'organization_id' => $incident->organization_id,
                    'monitor_id' => $incident->monitor_id,
                    'note' => $incident->acknowledgement_note,
                    'acknowledged_at' => $incident->acknowledged_at?->toIso8601String(),
                ])->values()->all(),
            // Without their configuration: it holds the organization's credentials.
            'notification_channels_created' => NotificationChannel::query()->withoutOrganization()
                ->where('created_by', $user->id)
                ->latest()
                ->get()
                ->map(fn (NotificationChannel $channel) => [
                    'id' => $channel->id,
                    'organization_id' => $channel->organization_id,
                    'name' => $channel->name,
                    'type' => $channel->type->value,
                    'created_at' => $channel->created_at?->toIso8601String(),
                ])->values()->all(),
            'incident_updates_posted' => IncidentUpdate::query()->withoutOrganization()
                ->where('created_by', $user->id)
                ->latest()
                ->get()
                ->map(fn (IncidentUpdate $update) => [
                    'id' => $update->id,
                    'organization_id' => $update->organization_id,
                    'incident_id' => $update->incident_id,
                    'status' => $update->status->value,
                    'message' => $update->message,
                    'created_at' => $update->created_at?->toIso8601String(),
                ])->values()->all(),
        ];
    }
}
