<?php

namespace Features\Monitoring\Shared\Support\Ai;

use RuntimeException;

/**
 * Raised when the AI provider cannot produce a usable answer.
 */
class AiUnavailable extends RuntimeException {}
