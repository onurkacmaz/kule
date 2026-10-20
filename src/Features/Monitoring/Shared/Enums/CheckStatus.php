<?php

namespace Features\Monitoring\Shared\Enums;

enum CheckStatus: string
{
    case UP = 'up';
    case DOWN = 'down';
}
