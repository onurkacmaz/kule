<?php

namespace Features\Monitoring\Shared\Alerting;

use RuntimeException;

/**
 * A channel could not deliver an alert; the message says why.
 */
class ChannelDeliveryFailed extends RuntimeException {}
