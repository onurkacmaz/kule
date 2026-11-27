<?php

namespace Features\Monitoring\Shared\Support\Inbound;

use Illuminate\Http\Request;

interface InboundAdapter
{
    /**
     * @throws InvalidInboundPayload|InvalidInboundSignature
     */
    public function parse(Request $request, ?string $secret): InboundSignal;
}
