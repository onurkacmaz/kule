<?php

namespace Features\Auth\SocialLogin\Infrastructure;

use RuntimeException;

/**
 * The provider refused the code or answered something unexpected.
 */
class SocialProviderException extends RuntimeException {}
