<?php

namespace Features\Monitoring\Shared\Enums;

enum MonitorStatus: string
{
    case PENDING = 'pending';
    case UP = 'up';
    // Up, but slower than its degraded threshold.
    case DEGRADED = 'degraded';
    case DOWN = 'down';
}
