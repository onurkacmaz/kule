<?php

namespace Features\Monitoring\Shared\Events;

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * A monitor answers slower than its threshold.
 */
class MonitorDegraded
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public Monitor $monitor,
        public int $responseTimeMs,
    ) {}
}
