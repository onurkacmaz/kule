<?php

namespace Features\Monitoring\Shared\Support;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Webhooks\Shared\Support\WebhookUrlGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Performs one check of a monitor.
 */
class MonitorProbe
{
    public function probe(Monitor $monitor): CheckResult
    {
        if ($monitor->isHeartbeat()) {
            return $this->missedHeartbeat($monitor);
        }

        return $this->request($monitor);
    }

    /**
     * A heartbeat monitor is only probed once its ping is overdue.
     */
    private function missedHeartbeat(Monitor $monitor): CheckResult
    {
        if (! $monitor->last_heartbeat_at) {
            return CheckResult::down('No heartbeat has been received yet.');
        }

        return CheckResult::down(sprintf(
            'No heartbeat received since %s (expected every %d seconds).',
            $monitor->last_heartbeat_at->toIso8601String(),
            $monitor->interval_seconds,
        ));
    }

    private function request(Monitor $monitor): CheckResult
    {
        // The URL was validated when the monitor was saved, but DNS may have
        // changed since: refuse to reach private networks (SSRF).
        if (! $monitor->url || ! WebhookUrlGuard::isAllowed($monitor->url)) {
            return CheckResult::down('The URL is not a public http(s) address.');
        }

        $startedAt = hrtime(true);

        try {
            $response = Http::withUserAgent((string) config('monitoring.user_agent'))
                ->timeout($monitor->timeout_seconds)
                ->connectTimeout(min($monitor->timeout_seconds, 10))
                // Redirects could lead to a private address; report them instead.
                ->withOptions(['allow_redirects' => false])
                ->send($monitor->method, $monitor->url);
        } catch (ConnectionException $exception) {
            return CheckResult::down('Connection failed: '.$exception->getMessage(), null, $this->elapsed($startedAt));
        } catch (Throwable $exception) {
            return CheckResult::down('Request failed: '.$exception->getMessage(), null, $this->elapsed($startedAt));
        }

        $responseTime = $this->elapsed($startedAt);
        $status = $response->status();

        $statusMatches = $monitor->expected_status !== null
            ? $status === $monitor->expected_status
            : $status < 400;

        if (! $statusMatches) {
            return CheckResult::down("Unexpected HTTP status {$status}.", $status, $responseTime);
        }

        if ($monitor->keyword !== null && $monitor->keyword !== '' && ! str_contains($response->body(), $monitor->keyword)) {
            return CheckResult::down("Keyword \"{$monitor->keyword}\" was not found in the response.", $status, $responseTime);
        }

        return CheckResult::up($status, $responseTime);
    }

    private function elapsed(int|float $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
