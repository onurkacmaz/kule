<?php

namespace Features\Monitoring\Shared\Support\Inbound;

use InvalidArgumentException;

/**
 * The provider's shared secret did not verify (401).
 */
class InvalidInboundSignature extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('The inbound signature is not valid.', 401);
    }
}
