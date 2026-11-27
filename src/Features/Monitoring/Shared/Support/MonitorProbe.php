<?php

namespace Features\Monitoring\Shared\Support;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\MonitorType;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Infrastructure\Security\Support\UrlGuard;
use Throwable;

/**
 * Performs one check of a monitor.
 */
class MonitorProbe
{
    public function __construct(
        private readonly NetworkProbe $network,
        private readonly GrpcProbe $grpc,
        private readonly BrowserRunnerClient $runner = new BrowserRunnerClient,
    ) {}

    public function probe(Monitor $monitor): CheckResult
    {
        return match ($monitor->type) {
            MonitorType::HEARTBEAT => $this->missedHeartbeat($monitor),
            MonitorType::TCP => $this->network->tcp((string) $monitor->host, (int) $monitor->port, $monitor->timeout_seconds),
            MonitorType::SMTP => $this->network->smtp((string) $monitor->host, (int) $monitor->port, $monitor->smtp_security ?? 'starttls', $monitor->timeout_seconds),
            MonitorType::UDP => $this->network->udp((string) $monitor->host, (int) $monitor->port, $monitor->udp_payload, $monitor->udp_expect, $monitor->timeout_seconds),
            MonitorType::GRPC => $this->grpc->check((string) $monitor->host, (int) $monitor->port, (bool) $monitor->grpc_tls, $monitor->grpc_service, $monitor->timeout_seconds),
            MonitorType::PING => $this->network->ping((string) $monitor->host, $monitor->timeout_seconds),
            MonitorType::DNS => $this->network->dns((string) $monitor->host, $monitor->dns_record_type ?? 'A', $monitor->dns_expected_value),
            MonitorType::HTTP => $this->request($monitor),
            MonitorType::BROWSER => $this->browser($monitor),
        };
    }

    /**
     * A heartbeat monitor is only probed once its ping is overdue.
     */
    private function missedHeartbeat(Monitor $monitor): CheckResult
    {
        if ($monitor->runIsOverdue()) {
            return CheckResult::down(sprintf(
                'The job started at %s and has not finished within %d seconds.',
                $monitor->last_run_started_at->toIso8601String(),
                $monitor->heartbeat_max_duration_seconds,
            ));
        }

        if (! $monitor->last_heartbeat_at) {
            return CheckResult::down('No heartbeat has been received yet.');
        }

        return CheckResult::down(sprintf(
            'No heartbeat received since %s (expected every %d seconds).',
            $monitor->last_heartbeat_at->toIso8601String(),
            $monitor->interval_seconds,
        ));
    }

    /**
     * Redirects followed at most when the monitor follows them.
     */
    public const int MAX_REDIRECTS = 5;

    /**
     * Walks the monitor's declarative steps in the runner's browser. The
     * runner's own SSRF guard is independent of this one; it is what actually
     * loads the page.
     *
     * @param  Monitor  $monitor  a browser monitor
     */
    private function browser(Monitor $monitor): CheckResult
    {
        $steps = $monitor->browser_steps ?? [];

        if ($steps === []) {
            return CheckResult::down('The check has no steps.');
        }

        $run = $this->runner->run($steps, $this->browserTimeoutMs($monitor));

        // The runner being unreachable says nothing about the customer's
        // site: the check is recorded as unknown, never as downtime.
        if ($run->unreachable) {
            return CheckResult::unknown($run->error ?? 'The browser runner is unreachable.');
        }

        if ($run->ok) {
            return CheckResult::up(null, $run->totalMs);
        }

        $result = CheckResult::down($this->stepFailure($steps, $run), null, $run->totalMs);

        return $run->screenshot !== null ? $result->withScreenshot($run->screenshot) : $result;
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     */
    private function stepFailure(array $steps, BrowserRunResult $run): string
    {
        $index = (int) ($run->failedStep ?? 0);
        $error = $run->stepError() ?? 'The step failed.';
        $name = $steps[$index]['name'] ?? null;

        return is_string($name) && $name !== ''
            ? sprintf('Step %d "%s": %s', $index + 1, $name, $error)
            : sprintf('Step %d: %s', $index + 1, $error);
    }

    /**
     * The runner holds 60 s hard; a monitor may only ask for less.
     */
    private function browserTimeoutMs(Monitor $monitor): int
    {
        return min(max((int) $monitor->timeout_seconds, 5), 60) * 1000;
    }

    private function request(Monitor $monitor): CheckResult
    {
        $url = (string) $monitor->url;
        $method = $monitor->method;
        $startedAt = hrtime(true);

        for ($hop = 0; ; $hop++) {
            // The URL was validated when the monitor was saved, but DNS may have
            // changed since, and redirects may lead anywhere: refuse to reach
            // private networks (SSRF) before every request.
            if ($url === '' || ! UrlGuard::isAllowed($url)) {
                return CheckResult::down('The URL is not a public http(s) address.');
            }

            try {
                $response = $this->send($monitor, $method, $url);
            } catch (ConnectionException $exception) {
                return CheckResult::down('Connection failed: '.$exception->getMessage(), null, $this->elapsed($startedAt));
            } catch (Throwable $exception) {
                return CheckResult::down('Request failed: '.$exception->getMessage(), null, $this->elapsed($startedAt));
            }

            $location = $response->header('Location');

            if (! $monitor->follow_redirects || ! $response->redirect() || $location === '' || $hop >= self::MAX_REDIRECTS) {
                break;
            }

            $url = (string) UriResolver::resolve(new Uri($url), new Uri($location));

            // Like browsers: 303, and 301/302 after a POST, continue with GET.
            if ($response->status() === 303 || (in_array($response->status(), [301, 302], true) && $method === 'POST')) {
                $method = 'GET';
            }
        }

        $responseTime = $this->elapsed($startedAt);

        return $this->evaluate($monitor, $response, $responseTime);
    }

    private function send(Monitor $monitor, string $method, string $url): Response
    {
        $request = Http::withUserAgent((string) config('monitoring.user_agent'))
            ->timeout($monitor->timeout_seconds)
            ->connectTimeout(min($monitor->timeout_seconds, 10))
            // Redirects are followed here, each one checked by the SSRF guard.
            ->withOptions(['allow_redirects' => false])
            ->withHeaders($monitor->request_headers ?? []);

        $auth = $monitor->request_auth;

        if (($auth['type'] ?? null) === 'basic') {
            $request->withBasicAuth((string) ($auth['username'] ?? ''), (string) ($auth['password'] ?? ''));
        } elseif (($auth['type'] ?? null) === 'bearer') {
            $request->withToken((string) ($auth['token'] ?? ''));
        }

        $body = $monitor->request_body;

        if ($body !== null && $body !== '' && ! in_array($method, ['GET', 'HEAD'], true)) {
            $type = collect($monitor->request_headers ?? [])->first(fn ($value, $name) => strtolower($name) === 'content-type')
                ?? (json_validate($body) ? 'application/json' : 'text/plain');

            $request->withBody($body, $type);
        }

        return $request->send($method, $url);
    }

    private function evaluate(Monitor $monitor, Response $response, int $responseTime): CheckResult
    {
        $status = $response->status();

        $statusMatches = $monitor->expected_status !== null
            ? $status === $monitor->expected_status
            : $status < 400;

        $failure = match (true) {
            ! $statusMatches => "Unexpected HTTP status {$status}.",
            $monitor->keyword !== null && $monitor->keyword !== '' && ! str_contains($response->body(), $monitor->keyword) => "Keyword \"{$monitor->keyword}\" was not found in the response.",
            default => ResponseAssertions::firstFailure($monitor->assertions ?? [], $response, $responseTime),
        };

        if ($failure !== null) {
            return CheckResult::down($failure, $status, $responseTime)
                ->withResponse(array_map(fn (array $values) => implode(', ', $values), $response->headers()), $response->body());
        }

        return CheckResult::up($status, $responseTime);
    }

    private function elapsed(int|float $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
