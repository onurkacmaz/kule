<?php

namespace Features\Monitoring\ReceiveInboundAlert\Application;

use Illuminate\Http\Request;

final readonly class ReceiveInboundAlert
{
    public function __construct(
        public string $token,
        public ?string $ip,
        public Request $request,
    ) {}
}
