<?php

namespace Features\Monitoring\Shared\Support\Reports;

/**
 * Puts the free-text cause of an incident in one of a few buckets, so a
 * report can say "most outages were timeouts" instead of listing every
 * message ("Connection to port 5432 failed: …", "HTTP 503", …) on its own.
 */
final class FailureClassifier
{
    public const array CATEGORIES = ['timeout', 'dns', 'tls', 'connection', 'http_5xx', 'http_4xx', 'assertion', 'heartbeat', 'browser', 'other'];

    /**
     * Ordered: the first matching rule wins, so the specific ones come first
     * ("Flow timed out at step 3" is a timeout, not a browser step;
     * "Unexpected HTTP status 503." is a 5xx, not an assertion).
     *
     * @var array<string, string>
     */
    private const array RULES = [
        'heartbeat' => '/heartbeat|exited with|exit code/',
        'timeout' => '/timed? ?out|timeout|curl error 28\b/',
        'tls' => '/\bssl\b|\btls\b|certificate|handshake|starttls|curl error (35|51|58|60)\b/',
        'dns' => '/could not resolve|does not resolve|curl error 6\b|no [a-z]+ record|\brecords? of\b|\bdns\b|nxdomain/',
        'http_5xx' => '/(http|status)( status)? 5\d\d\b|grpc endpoint returned http 5/',
        'http_4xx' => '/(http|status)( status)? 4\d\d\b|grpc endpoint returned http 4/',
        'connection' => '/refused|connection|reset by peer|unreachable|no route|no reply to ping|could not be sent|could not be read|curl error 7\b|no udp response|udp receive failed/',
        'browser' => '/browser|step \d+|could not click|screenshot/',
        'assertion' => '/keyword|assertion|expected|unexpected|does not contain|mismatch|not found|grpc/',
    ];

    public static function classify(?string $cause): string
    {
        $text = mb_strtolower(trim((string) $cause));

        if ($text === '') {
            return 'other';
        }

        foreach (self::RULES as $category => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return $category;
            }
        }

        return 'other';
    }
}
