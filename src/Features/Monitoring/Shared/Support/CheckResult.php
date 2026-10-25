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
     * Keep what the server answered, to find the cause of a failure.
     */
    public function withResponse(array $headers, string $body): self
    {
        return new self(
            $this->status, $this->statusCode, $this->responseTimeMs, $this->error, $this->checkedAt,
            array_slice($headers, 0, 50, true),
            mb_strcut($body, 0, 4096),
            $this->region,
        );
    }

    public function fromRegion(?string $region): self
    {
        return new self(
            $this->status, $this->statusCode, $this->responseTimeMs, $this->error, $this->checkedAt,
            $this->responseHeaders, $this->responseBody, $region,
        );
    }

    public function isUp(): bool
    {
        return $this->status === CheckStatus::UP;
    }
}
