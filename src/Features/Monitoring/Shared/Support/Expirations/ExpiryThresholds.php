<?php

namespace Features\Monitoring\Shared\Support\Expirations;

/**
 * When to alert about an expiration: once when it gets within the chosen
 * number of days, then again at 7, 3 and 1 day(s) and when it expires.
 */
final class ExpiryThresholds
{
    /**
     * The threshold the days left fall into, or null when it is not time to
     * alert yet.
     */
    public static function bucket(int $alertDays, int $daysLeft): ?int
    {
        if ($daysLeft > $alertDays) {
            return null;
        }

        $thresholds = array_values(array_unique(array_filter([$alertDays, 7, 3, 1, 0], fn (int $days) => $days <= $alertDays)));
        sort($thresholds);

        foreach ($thresholds as $threshold) {
            if ($daysLeft <= $threshold) {
                return $threshold;
            }
        }

        return $alertDays;
    }

    /**
     * Whether the bucket was not alerted yet for the current expiration.
     */
    public static function shouldAlert(?int $bucket, ?int $alreadyAlerted): bool
    {
        return $bucket !== null && ($alreadyAlerted === null || $bucket < $alreadyAlerted);
    }
}
