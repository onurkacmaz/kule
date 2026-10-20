<?php

namespace Features\Monitoring\Shared\Enums;

enum IncidentStatus: string
{
    case OPEN = 'open';
    case RESOLVED = 'resolved';
}
