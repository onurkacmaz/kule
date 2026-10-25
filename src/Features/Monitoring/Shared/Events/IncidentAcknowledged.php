<?php

namespace Features\Monitoring\Shared\Events;

use App\Models\User;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class IncidentAcknowledged
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public Incident $incident,
        // Null when acknowledged from an alert's link.
        public ?User $user,
    ) {}
}
