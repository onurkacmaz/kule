<?php

namespace Features\StatusPage\Shared\Support;

use Closure;
use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Illuminate\Support\Facades\DB;
use Infrastructure\Cache\CacheService;

/**
 * Cache of the public status pages.
 *
 * A page is forgotten as soon as it is edited or one of its monitors changes
 * status, name or pause state. The cache lifetime only bounds how old the
 * uptime figures can get.
 */
final class StatusPageCache
{
    public static function remember(StatusPage $page, Closure $build): array
    {
        return CacheService::remember(
            self::key($page->id),
            $build,
            (int) config('monitoring.status_page_cache_seconds', 30),
        );
    }

    public static function rememberFeed(StatusPage $page, Closure $build): string
    {
        return CacheService::remember(
            self::key($page->id).':feed',
            $build,
            (int) config('monitoring.status_page_cache_seconds', 30),
        );
    }

    public static function forget(string $statusPageId): void
    {
        // After the commit, so that a request in between cannot cache the old data again.
        DB::afterCommit(function () use ($statusPageId): void {
            CacheService::forget(self::key($statusPageId));
            CacheService::forget(self::key($statusPageId).':feed');
        });
    }

    public static function forgetForMonitor(string $monitorId): void
    {
        DB::table('status_page_monitor')
            ->where('monitor_id', $monitorId)
            ->pluck('status_page_id')
            ->each(fn (string $statusPageId) => self::forget($statusPageId));
    }

    private static function key(string $statusPageId): string
    {
        return "status-page:{$statusPageId}";
    }
}
