<?php

namespace Features\Monitoring\Shared\Support;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;

/**
 * Links in outage alerts that acknowledge the incident without signing in,
 * so whoever reads the alert in Slack, Telegram... can take it. The token is
 * the incident's id signed with the application key; it only works while the
 * incident is open and unacknowledged.
 */
final class AcknowledgementLink
{
    public static function token(string $incidentId): string
    {
        return $incidentId.'.'.self::signature($incidentId);
    }

    public static function url(string $incidentId): string
    {
        return rtrim((string) (config('app.frontend_url') ?: config('app.url')), '/').'/acknowledge/'.self::token($incidentId);
    }

    public static function incident(string $token): ?Incident
    {
        [$id, $signature] = array_pad(explode('.', $token, 2), 2, '');

        if (! preg_match('/^[0-9a-f-]{36}$/i', $id) || ! hash_equals(self::signature($id), $signature)) {
            return null;
        }

        return Incident::query()->withoutOrganization()->with(['monitor' => fn ($query) => $query->withoutOrganization()])->find($id);
    }

    private static function signature(string $incidentId): string
    {
        return substr(hash_hmac('sha256', 'incident-acknowledgement:'.$incidentId, (string) config('app.key')), 0, 40);
    }
}
