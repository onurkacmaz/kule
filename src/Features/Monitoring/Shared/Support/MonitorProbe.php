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
use LogicException;
use Throwable;

/**
 * Performs one check of a monitor.
 */
class MonitorProbe
{
    public function __construct(
        private readonly NetworkProbe $network,
        private readonly GrpcProbe $grpc,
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
            // Alerts push results to the receiver; there is nothing to probe.
            MonitorType::INBOUND => throw new LogicException('Inbound monitors are not actively probed.'),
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
