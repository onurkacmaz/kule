<?php

namespace Features\Monitoring\Shared\Support;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;

/**
 * The places checks run from. Each region has its own queue (`checks-<id>`),
 * consumed by a worker deployed there; with a single region, checks use the
 * default queue as before.
 */
final class CheckRegions
{
    /**
     * @return array<string, string> id => name
     */
    public static function all(): array
    {
        $regions = (array) config('monitoring.regions', []);

        return $regions === [] ? ['default' => 'Default'] : $regions;
    }

    public static function isMultiRegion(): bool
    {
        return count(self::all()) > 1;
    }

    /**
     * The regions a monitor is checked from, in configuration order.
     *
     * @return list<string>
     */
    public static function forMonitor(Monitor $monitor): array
    {
        $configured = array_keys(self::all());
        $chosen = array_values(array_intersect($configured, (array) ($monitor->regions ?? [])));

        return $chosen === [] ? $configured : $chosen;
    }

    /**
     * The region of the next check: the monitor's regions take turns.
     */
    public static function next(Monitor $monitor): string
    {
        $regions = self::forMonitor($monitor);
        $round = intdiv(now()->getTimestamp(), max(1, $monitor->interval_seconds));

        return $regions[($round + crc32($monitor->id)) % count($regions)];
    }

    /**
     * Another region to confirm a failure from, or null when there is none.
     */
    public static function confirmationFor(Monitor $monitor, string $region): ?string
    {
        foreach (self::forMonitor($monitor) as $candidate) {
            if ($candidate !== $region) {
                return $candidate;
            }
        }

        return null;
    }

    public static function queue(string $region): ?string
    {
        return self::isMultiRegion() ? "checks-{$region}" : null;
    }

    /**
     * @param  array<string, string>  $value  "eu=Europe (Frankfurt),us=United States (Virginia)"
     * @return array<string, string>
     */
    public static function parse(?string $value): array
    {
        $regions = [];

        foreach (array_filter(array_map('trim', explode(',', (string) $value))) as $entry) {
            [$id, $name] = array_pad(explode('=', $entry, 2), 2, null);
            $id = strtolower(trim((string) $id));

            if (preg_match('/^[a-z0-9-]{1,30}$/', $id)) {
                $regions[$id] = trim((string) ($name ?? $id)) ?: $id;
            }
        }

        return $regions;
    }
}
