<?php

namespace Features\Monitoring\Shared\Support;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Enums\MonitorType;
use Features\Monitoring\Shared\Support\ApiFlow\ApiFlowRunner;
use Illuminate\Http\Client\Response;
use LogicException;

/**
 * Performs one check of a monitor.
 */
class MonitorProbe
{
    public function __construct(
        private readonly NetworkProbe $network,
        private readonly GrpcProbe $grpc,
        private readonly HttpStepClient $httpStepClient,
        private readonly ApiFlowRunner $apiFlowRunner,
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
            MonitorType::API_FLOW => $this->apiFlowRunner->run($monitor),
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

    private function request(Monitor $monitor): CheckResult
    {
        $startedAt = hrtime(true);

        $result = $this->httpStepClient->send([
            'method' => (string) $monitor->method,
            'url' => (string) $monitor->url,
            'headers' => $monitor->request_headers,
            'body' => $monitor->request_body,
            'auth' => $monitor->request_auth,
            'follow_redirects' => (bool) $monitor->follow_redirects,
        ], (int) $monitor->timeout_seconds);

        if ($result instanceof CheckResult) {
            return $result;
        }

        return $this->evaluate($monitor, $result, $this->elapsed($startedAt));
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
