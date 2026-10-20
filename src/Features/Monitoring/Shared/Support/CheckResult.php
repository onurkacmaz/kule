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
    ) {}

    public static function up(?int $statusCode = null, ?int $responseTimeMs = null): self
    {
        return new self(CheckStatus::UP, $statusCode, $responseTimeMs, null, now());
    }

    public static function down(string $error, ?int $statusCode = null, ?int $responseTimeMs = null): self
    {
        return new self(CheckStatus::DOWN, $statusCode, $responseTimeMs, Str::limit($error, 495), now());
    }

    public function isUp(): bool
    {
        return $this->status === CheckStatus::UP;
    }
}
