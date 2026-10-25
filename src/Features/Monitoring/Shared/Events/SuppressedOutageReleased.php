<?php

namespace Features\Monitoring\Shared\Events;

use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * An outage nobody was alerted about (dependency or flapping) turned out to
 * be one of its own: the team is alerted now.
 */
class SuppressedOutageReleased
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public Monitor $monitor,
        public Incident $incident,
    ) {}
}
