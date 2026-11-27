<?php

namespace Features\Monitoring\Shared\Support;

use Carbon\Carbon;
use Features\Monitoring\Shared\Enums\CheckStatus;
use Illuminate\Support\Str;

/**
 * Outcome of a single check of a monitor.
 */
final readonly class CheckResult
{
    public function __construct(
        public CheckStatus $status,
        public ?int $statusCode,
        public ?int $responseTimeMs,
        public ?string $error,
        public Carbon $checkedAt,
        public ?array $responseHeaders = null,
        public ?string $responseBody = null,
        public ?string $region = null,
        public ?array $steps = null,
        public ?string $screenshot = null,
    ) {}

    public static function up(?int $statusCode = null, ?int $responseTimeMs = null): self
    {
        return new self(CheckStatus::UP, $statusCode, $responseTimeMs, null, now());
    }

    public static function down(string $error, ?int $statusCode = null, ?int $responseTimeMs = null): self
    {
        return new self(CheckStatus::DOWN, $statusCode, $responseTimeMs, Str::limit($error, 495), now());
    }

    /**
     * The check could not say anything about the site (the browser runner was
     * unreachable): recorded as it happened, but never a failure of the site.
     */
    public static function unknown(string $error, ?int $responseTimeMs = null): self
    {
        return new self(CheckStatus::UNKNOWN, null, $responseTimeMs, Str::limit($error, 495), now());
    }

    /**
     * Keep what the server answered, to find the cause of a failure.
     */
    public function withResponse(array $headers, string $body): self
    {
        return new self(
            $this->status, $this->statusCode, $this->responseTimeMs, $this->error, $this->checkedAt,
            array_slice($headers, 0, 50, true),
            mb_strcut($body, 0, 4096),
            $this->region,
            $this->steps,
            $this->screenshot,
        );
    }

    public function fromRegion(?string $region): self
    {
        return new self(
            $this->status, $this->statusCode, $this->responseTimeMs, $this->error, $this->checkedAt,
            $this->responseHeaders, $this->responseBody, $region, $this->steps, $this->screenshot,
        );
    }

    /** @param list<array{name: string, status_code: int|null, response_time_ms: int, ok: bool}> $steps */
    public function withSteps(array $steps): self
    {
        return new self(
            $this->status, $this->statusCode, $this->responseTimeMs, $this->error, $this->checkedAt,
            $this->responseHeaders, $this->responseBody, $this->region, $steps, $this->screenshot,
        );
    }

    /**
     * What the browser saw when the check failed, as raw PNG bytes.
     */
    public function withScreenshot(string $bytes): self
    {
        return new self(
            $this->status, $this->statusCode, $this->responseTimeMs, $this->error, $this->checkedAt,
            $this->responseHeaders, $this->responseBody, $this->region, $this->steps, $bytes,
        );
    }

    public function isUp(): bool
    {
        return $this->status === CheckStatus::UP;
    }
}
