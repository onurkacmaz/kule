<?php

namespace Features\Monitoring\Shared\Support;

use App\Models\Organization;
use Closure;
use InvalidArgumentException;

/**
 * Counts the resources of an organization that are limited by its plan.
 *
 * The boilerplate's UsageTracker only knows how to count "users" and
 * "api_calls"; every other resource counts as 0, so its `limit:<resource>`
 * middleware never blocks them. Modules register a counter here instead.
 */
final class ResourceCounters
{
    /**
     * @var array<string, Closure(Organization): int>
     */
    private static array $counters = [];

    /**
     * @param  Closure(Organization): int  $counter
     */
    public static function register(string $resource, Closure $counter): void
    {
        self::$counters[$resource] = $counter;
    }

    public static function has(string $resource): bool
    {
        return isset(self::$counters[$resource]);
    }

    public static function count(string $resource, Organization $organization): int
    {
        if (! self::has($resource)) {
            throw new InvalidArgumentException("No counter is registered for [{$resource}].");
        }

        return (int) (self::$counters[$resource])($organization);
    }
}
