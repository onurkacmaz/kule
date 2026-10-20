<?php

namespace Features\Monitoring\Shared\Enums;

enum MonitorStatus: string
{
    case PENDING = 'pending';
    case UP = 'up';
    case DOWN = 'down';
}
