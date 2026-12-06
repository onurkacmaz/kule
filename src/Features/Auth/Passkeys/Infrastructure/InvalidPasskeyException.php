<?php

namespace Features\Auth\Passkeys\Infrastructure;

use RuntimeException;

/**
 * A passkey registration or assertion that must not be accepted. The
 * message says why, for the logs; people only see a generic answer.
 */
class InvalidPasskeyException extends RuntimeException {}
