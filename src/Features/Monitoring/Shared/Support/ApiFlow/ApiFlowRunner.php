<?php

namespace Features\Monitoring\Shared\Support\ApiFlow;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\HttpStepClient;
use Features\Monitoring\Shared\Support\ResponseAssertions;
use Illuminate\Http\Client\Response;

/**
 * Runs an ordered API flow within one total timeout budget.
 */
final class ApiFlowRunner
{
    public function __construct(private readonly HttpStepClient $client) {}

    public function run(Monitor $monitor): CheckResult
    {
        /** @var list<array<string, mixed>> $steps */
        $steps = $monitor->steps ?? [];

        if ($steps === []) {
            return CheckResult::down('No API flow steps are configured.');
        }

        $variables = new VariableBag;
        $budgetMs = (int) $monitor->timeout_seconds * 1000;
        $startedAt = hrtime(true);
        $lastStatusCode = null;

        foreach ($steps as $index => $step) {
            $number = $index + 1;
            $name = (string) ($step['name'] ?? "Step {$number}");
            $label = $this->label($number, $name);
            $remainingMs = $budgetMs - $this->elapsed($startedAt);

            if ($remainingMs < 1000) {
                return CheckResult::down("Flow timed out at step {$number} \"{$name}\".", null, $this->elapsed($startedAt));
            }

            try {
                $spec = $this->spec($step, $variables);
            } catch (MissingVariable|InvalidVariableValue $exception) {
                return CheckResult::down("{$label}: {$exception->getMessage()}.", null, $this->elapsed($startedAt));
            }

            $stepStartedAt = hrtime(true);
            $response = $this->client->send($spec, intdiv($remainingMs, 1000));
            $responseTimeMs = $this->elapsed($stepStartedAt);

            if ($response instanceof CheckResult) {
                return CheckResult::down("{$label}: {$response->error}", null, $this->elapsed($startedAt));
            }

            $lastStatusCode = $response->status();
            $failure = $this->firstFailure($step, $response, $responseTimeMs);

            if ($failure !== null) {
                return $this->responseFailure($label, $failure, $lastStatusCode, $this->elapsed($startedAt), $response, $variables);
            }

            try {
                foreach ($this->extractionRules($step) as $rule) {
                    $variables->extract($response, $rule);
                }
            } catch (MissingVariable $exception) {
                return $this->responseFailure($label, $exception->getMessage().'.', $lastStatusCode, $this->elapsed($startedAt), $response, $variables);
            }
        }

        return CheckResult::up($lastStatusCode, $this->elapsed($startedAt));
    }

    /** @param array<string, mixed> $step */
    private function spec(array $step, VariableBag $variables): array
    {
        $headers = [];

        foreach ((array) ($step['headers'] ?? []) as $header => $value) {
            if (preg_match('/[\r\n]/', (string) $header)) {
                throw new InvalidVariableValue('header name contains a line break');
            }

            $headers[(string) $header] = $variables->interpolateHeader((string) $value);
        }

        $body = $step['body'] ?? null;

        return [
            'method' => strtoupper((string) ($step['method'] ?? 'GET')),
            'url' => $variables->interpolate((string) ($step['url'] ?? '')),
            'headers' => $headers,
            'body' => $body === null || $body === '' ? null : $variables->interpolate((string) $body),
            'auth' => $step['auth'] ?? null,
            'follow_redirects' => (bool) ($step['follow_redirects'] ?? false),
        ];
    }

    /**
     * @param array<string, mixed> $step
     * @return list<array{name: string, from: string, path: string}>
     */
    private function extractionRules(array $step): array
    {
        $rules = (array) ($step['extract'] ?? []);

        if (isset($rules['name'])) {
            $rules = [$rules];
        }

        return $rules;
    }

    /** @param array<string, mixed> $step */
    private function firstFailure(array $step, Response $response, int $responseTimeMs): ?string
    {
        $status = $response->status();
        $expectedStatus = $step['expected_status'] ?? null;
        $statusMatches = $expectedStatus !== null
            ? $status === (int) $expectedStatus
            : $status < 400;

        if (! $statusMatches) {
            return "Unexpected HTTP status {$status}.";
        }

        return ResponseAssertions::firstFailure((array) ($step['assertions'] ?? []), $response, $responseTimeMs);
    }

    private function responseFailure(
        string $label,
        string $failure,
        int $statusCode,
        int $responseTimeMs,
        Response $response,
        VariableBag $variables,
    ): CheckResult {
        $headers = array_map(fn (array $values): string => implode(', ', $values), $response->headers());

        return CheckResult::down("{$label}: {$failure}", $statusCode, $responseTimeMs)
            ->withResponse($variables->redactHeaders($headers), $variables->redact($response->body()));
    }

    private function label(int $number, string $name): string
    {
        return "Step {$number} \"{$name}\"";
    }

    private function elapsed(int|float $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
