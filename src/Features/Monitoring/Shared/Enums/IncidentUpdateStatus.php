<?php

namespace Features\Monitoring\Shared\Enums;

/**
 * Where the team stands on an incident, as told to the status page visitors.
 * It is what people say, not what the checks measure: the incident itself is
 * still resolved by the monitor coming back up.
 */
enum IncidentUpdateStatus: string
{
    case INVESTIGATING = 'investigating';
    case IDENTIFIED = 'identified';
    case MONITORING = 'monitoring';
    case RESOLVED = 'resolved';
}
