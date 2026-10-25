<?php

namespace Features\Monitoring\Shared\Events;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class MonitorStartedFlapping
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public Monitor $monitor,
        public ?Incident $incident = null,
    ) {}
}
