<?php

namespace Features\Monitoring\Shared\Enums;

enum CheckStatus: string
{
    case UP = 'up';
    case DOWN = 'down';

    /**
     * The check could not say anything about the site, e.g. the browser
     * runner was unreachable: recorded, but never counted as downtime.
     */
    case UNKNOWN = 'unknown';
}
