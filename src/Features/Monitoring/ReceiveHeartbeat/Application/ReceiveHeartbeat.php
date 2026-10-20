<?php

namespace Features\Monitoring\ReceiveHeartbeat\Application;

class ReceiveHeartbeat
{
    public function __construct(
        public string $token,
        public ?string $ip,
    ) {}
}
