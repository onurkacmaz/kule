<?php

namespace Features\Auth\Shared\Support;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Single-use values in the cache (WebAuthn challenges, OAuth states, e-mailed
 * codes) taken under an atomic lock, so two concurrent requests can never
 * both use one. A plain get-then-forget lets both read the value before
 * either deletes it.
 */
final class SingleUse
{
    private const int LOCK_SECONDS = 10;

    /**
     * Take the value out of the cache; null when it is missing, already taken,
     * or another request is taking it right now.
     */
    public static function take(string $key): mixed
    {
        return self::exclusive($key, fn () => Cache::pull($key), busy: null);
    }

    /**
     * Run $work while holding the key's lock, or answer $busy when another
     * request holds it.
     *
     * @template T
     * @template B
     *
     * @param  Closure(): T  $work
     * @param  B  $busy
     * @return T|B
     */
    public static function exclusive(string $key, Closure $work, mixed $busy): mixed
    {
        $lock = Cache::lock(self::lockName($key), self::LOCK_SECONDS);

        if (! $lock->get()) {
            return $busy;
        }

        try {
            return $work();
        } finally {
            $lock->release();
        }
    }

    public static function lockName(string $key): string
    {
        return 'single-use:'.$key;
    }
}
