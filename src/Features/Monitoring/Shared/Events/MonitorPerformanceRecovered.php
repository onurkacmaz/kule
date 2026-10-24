<?php

namespace Features\Monitoring\Shared\Events;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A degraded monitor answers fast again.
 */
class MonitorPerformanceRecovered
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public Monitor $monitor,
        public int $responseTimeMs,
    ) {}
}
