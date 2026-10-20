<?php

namespace Features\Monitoring\Shared\Enums;

enum MonitorType: string
{
    // The application requests the URL on every interval.
    case HTTP = 'http';

    // An external job pings the monitor's heartbeat URL on every interval.
    case HEARTBEAT = 'heartbeat';
}
