<?php

namespace Features\Monitoring\Shared\Support\Inbound;

use InvalidArgumentException;

/**
 * An alert arrived, but its shape is not one the adapter understands (422).
 */
class InvalidInboundPayload extends InvalidArgumentException
{
    public function __construct(string $message = 'The inbound payload is not supported.')
    {
        parent::__construct($message, 422);
    }
}
