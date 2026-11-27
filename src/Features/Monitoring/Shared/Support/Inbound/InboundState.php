<?php

namespace Features\Monitoring\Shared\Support\Inbound;

enum InboundState: string
{
    case FIRING = 'firing';

    case RESOLVED = 'resolved';
}
