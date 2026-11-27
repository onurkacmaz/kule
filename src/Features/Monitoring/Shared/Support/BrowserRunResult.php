<?php

namespace Features\Monitoring\Shared\Support;

/**
 * What the browser runner answered for one run of a monitor's steps.
 */
final readonly class BrowserRunResult
{
    /**
     * @param  list<array{name: string, ok: bool, ms: int, error?: string}>  $steps  the steps that ran, in order
     * @param  string|null  $screenshot  raw PNG bytes of the page at the failure
     */
    public function __construct(
        public bool $ok,
        public int $totalMs,
        public array $steps,
        public ?int $failedStep,
        public ?string $screenshot,
        public bool $unreachable,
        public ?string $error = null,
    ) {}

    public static function unreachable(string $error): self
    {
        return new self(false, 0, [], null, null, true, $error);
    }

    /**
     * The runner's payload, or null when it did not answer anything the
     * client can trust (a broken runner is never the site's failure).
     *
     * @param  array<string, mixed>  $payload
     */
    public static function fromPayload(array $payload): ?self
    {
        $steps = $payload['steps'] ?? null;
        $failedStep = $payload['failedStep'] ?? null;
        $screenshot = $payload['screenshot'] ?? null;

        if (! is_bool($payload['ok'] ?? null) || ! is_int($payload['totalMs'] ?? null) || ! is_array($steps)) {
            return null;
        }

        if ($failedStep !== null && ! is_int($failedStep)) {
            return null;
        }

        if ($screenshot !== null && ! is_string($screenshot)) {
            return null;
        }

        return new self(
            $payload['ok'],
            max(0, $payload['totalMs']),
            $steps,
            $failedStep,
            $screenshot === null ? null : (base64_decode($screenshot, true) ?: null),
            false,
        );
    }

    /**
     * The failing step's error, as the runner worded it.
     */
    public function stepError(): ?string
    {
        if ($this->failedStep === null) {
            return null;
        }

        return $this->steps[$this->failedStep]['error'] ?? null;
    }
}
