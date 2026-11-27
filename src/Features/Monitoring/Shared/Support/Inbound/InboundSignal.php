<?php

namespace Features\Monitoring\Shared\Support\Inbound;

/**
 * The provider-independent meaning of an incoming alert.
 */
final readonly class InboundSignal
{
    public function __construct(
        public InboundState $state,
        public string $title,
        public ?string $detail = null,
    ) {}
}
