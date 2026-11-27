<?php

namespace Features\Monitoring\Shared\Support\Ai;

use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\MonitorCheck;
use Features\Monitoring\Shared\Enums\CheckStatus;
use Features\Monitoring\Shared\Support\PerformanceStats;

/**
 * Builds a compact, redacted view of an incident for the AI summarizer.
 *
 * Only facts that are safe to send to a third party are included: no request
 * or response bodies, headers, auth, URLs with paths or query strings, or any
 * user e-mail addresses. Monitor checks are sampled so a long incident never
 * blows up the prompt.
 */
final class IncidentContext
{
    public const int MAX_CHECKS = 40;

    /**
     * @return array{incident: array<string, mixed>, monitor: array<string, mixed>, timeline: list<array<string, mixed>>, checks: list<array<string, mixed>>, updates: list<array<string, mixed>>, performance: array<string, mixed>}
     */
    public static function for(Incident $incident): array
    {
        $incident->loadMissing(['monitor', 'updates.author', 'acknowledger']);

        $monitor = $incident->monitor;
        $start = CarbonImmutable::instance($incident->started_at);
        $end = $incident->resolved_at !== null
            ? CarbonImmutable::instance($incident->resolved_at)
            : CarbonImmutable::now();

        $allChecks = MonitorCheck::query()
            ->withoutOrganization()
            ->where('monitor_id', $incident->monitor_id)
            ->where('checked_at', '>=', $start)
            ->where('checked_at', '<=', $end)
            ->orderBy('checked_at')
            ->get();

        $sampled = self::sample($allChecks->all());

        $failedChecks = array_values(array_filter(
            $sampled,
            fn (MonitorCheck $check): bool => $check->status !== CheckStatus::UP
        ));

        // Fall back to the most recent failed checks when sampling dropped them.
        if ($failedChecks === [] && $allChecks->isNotEmpty()) {
            $failedChecks = array_values(array_filter(
                $allChecks->all(),
                fn (MonitorCheck $check): bool => $check->status !== CheckStatus::UP
            ));
            $failedChecks = array_slice($failedChecks, -self::MAX_CHECKS);
        }

        $timeline = self::timeline($allChecks->all());

        $updates = $incident->updates->map(function ($update): array {
            $author = $update->author;

            return [
                'status' => $update->status instanceof \BackedEnum ? $update->status->value : (string) $update->status,
                'message' => self::truncate((string) $update->message, 500),
                'author' => $author !== null ? self::firstName($author->name) : null,
                'created_at' => $update->created_at?->toIso8601String(),
            ];
        })->values()->all();

        $duringTimes = $allChecks
            ->filter(fn (MonitorCheck $check): bool => $check->status === CheckStatus::UP && $check->response_time_ms !== null)
            ->pluck('response_time_ms')
            ->map(fn ($value): int => (int) $value)
            ->all();

        $beforeChecks = MonitorCheck::query()
            ->withoutOrganization()
            ->where('monitor_id', $incident->monitor_id)
            ->where('checked_at', '<', $start)
            ->orderByDesc('checked_at')
            ->limit(200)
            ->get();

        $beforeTimes = $beforeChecks
            ->filter(fn (MonitorCheck $check): bool => $check->status === CheckStatus::UP && $check->response_time_ms !== null)
            ->pluck('response_time_ms')
            ->map(fn ($value): int => (int) $value)
            ->all();

        return [
            'incident' => [
                'id' => $incident->id,
                'title' => $incident->title,
                'status' => $incident->status instanceof \BackedEnum ? $incident->status->value : (string) $incident->status,
                'cause' => $incident->cause,
                'started_at' => $start->toIso8601String(),
                'resolved_at' => $incident->resolved_at?->toIso8601String(),
                'duration_seconds' => $incident->durationInSeconds(),
                'acknowledged_by' => $incident->acknowledger !== null ? self::firstName($incident->acknowledger->name) : null,
                'acknowledged_at' => $incident->acknowledged_at?->toIso8601String(),
                'acknowledgement_note' => $incident->acknowledgement_note !== null
                    ? self::truncate((string) $incident->acknowledgement_note, 500)
                    : null,
                'suppressed_reason' => $incident->suppressed_reason,
            ],
            'monitor' => [
                'id' => $monitor?->id,
                'name' => $monitor?->name,
                'type' => $monitor?->type instanceof \BackedEnum ? $monitor->type->value : (string) $monitor?->type,
                'host' => self::hostOf($monitor),
            ],
            'timeline' => $timeline,
            'checks' => array_map([self::class, 'checkArray'], $failedChecks === [] ? $sampled : $failedChecks),
            'updates' => $updates,
            'performance' => [
                'during_incident' => PerformanceStats::percentiles($duringTimes),
                'baseline' => PerformanceStats::percentiles($beforeTimes),
            ],
        ];
    }

    /**
     * @param  list<MonitorCheck>  $checks
     * @return list<MonitorCheck>
     */
    private static function sample(array $checks): array
    {
        $count = count($checks);

        if ($count <= self::MAX_CHECKS) {
            return $checks;
        }

        $selected = [0, $count - 1];

        // Status-change points.
        $statusChanges = [];
        $previous = null;
        foreach ($checks as $index => $check) {
            $status = $check->status instanceof \BackedEnum ? $check->status->value : (string) $check->status;
            if ($previous !== null && $status !== $previous) {
                $statusChanges[] = $index;
            }
            $previous = $status;
        }

        // First and last failure.
        $firstFailure = null;
        $lastFailure = null;
        foreach ($checks as $index => $check) {
            $status = $check->status instanceof \BackedEnum ? $check->status->value : (string) $check->status;
            if ($status !== CheckStatus::UP->value) {
                if ($firstFailure === null) {
                    $firstFailure = $index;
                }
                $lastFailure = $index;
            }
        }

        foreach ([$firstFailure, $lastFailure] as $index) {
            if ($index !== null) {
                $selected[] = $index;
            }
        }

        $selected = array_values(array_unique($selected));

        $remaining = self::MAX_CHECKS - count($selected);
        if ($remaining > 0 && $statusChanges !== []) {
            // Spread status changes evenly across the remaining slots.
            $changes = array_values(array_unique(array_diff($statusChanges, $selected)));
            if (count($changes) <= $remaining) {
                $selected = array_merge($selected, $changes);
            } else {
                $step = max(1, (int) floor(count($changes) / $remaining));
                for ($i = 0; $i < $remaining && $i * $step < count($changes); $i++) {
                    $selected[] = $changes[$i * $step];
                }
            }
        }

        $selected = array_values(array_unique($selected));
        sort($selected);

        // Guarantee the cap even if unique count exceeded it.
        if (count($selected) > self::MAX_CHECKS) {
            $selected = array_slice($selected, 0, self::MAX_CHECKS);
        }

        return array_values(array_map(fn (int $index): MonitorCheck => $checks[$index], $selected));
    }

    /**
     * @param  list<MonitorCheck>  $checks
     * @return list<array<string, mixed>>
     */
    private static function timeline(array $checks): array
    {
        $points = [];
        $previous = null;
        foreach ($checks as $check) {
            $status = $check->status instanceof \BackedEnum ? $check->status->value : (string) $check->status;
            if ($previous === null || $status !== $previous) {
                $points[] = [
                    'checked_at' => $check->checked_at?->toIso8601String(),
                    'status' => $status,
                    'status_code' => $check->status_code,
                    'response_time_ms' => $check->response_time_ms,
                ];
            }
            $previous = $status;
        }

        if (count($points) > self::MAX_CHECKS) {
            $points = array_slice($points, 0, self::MAX_CHECKS);
        }

        return array_values($points);
    }

    private static function checkArray(MonitorCheck $check): array
    {
        return [
            'checked_at' => $check->checked_at?->toIso8601String(),
            'status' => $check->status instanceof \BackedEnum ? $check->status->value : (string) $check->status,
            'status_code' => $check->status_code,
            'response_time_ms' => $check->response_time_ms,
            'error' => $check->error !== null ? self::truncate(self::scrub((string) $check->error), 200) : null,
        ];
    }

    /**
     * Error strings often echo the address that failed: drop credentials, paths and query strings from them.
     */
    private static function scrub(string $error): string
    {
        return (string) preg_replace_callback(
            '#https?://[^\s"\'<>]+#i',
            function (array $match): string {
                $parts = parse_url($match[0]);

                return ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '[host]');
            },
            $error,
        );
    }

    private static function truncate(string $value, int $limit): string
    {
        return mb_substr($value, 0, $limit);
    }

    private static function firstName(?string $name): ?string
    {
        if ($name === null || trim($name) === '') {
            return null;
        }

        $parts = preg_split('/\s+/u', trim($name)) ?: [];

        return $parts[0] ?? null;
    }

    private static function hostOf($monitor): ?string
    {
        if ($monitor === null) {
            return null;
        }

        if (isset($monitor->host) && $monitor->host !== null && $monitor->host !== '') {
            return (string) $monitor->host;
        }

        $url = $monitor->url ?? null;

        if ($url === null || $url === '') {
            return null;
        }

        $host = parse_url((string) $url, PHP_URL_HOST);

        if (is_string($host) && $host !== '') {
            return $host;
        }

        // Strip any path/query manually as a fallback.
        $value = (string) $url;
        $value = preg_replace('#^https?://#i', '', $value) ?? $value;
        $value = explode('/', $value)[0];
        $value = explode('?', $value)[0];

        return $value !== '' ? $value : null;
    }
}
