<?php

namespace Features\Monitoring\Shared\Support\Inbound;

use Illuminate\Http\Request;

/**
 * A small, documented shape for tools without a native adapter:
 * {"status": "firing|resolved|down|up", "title": "...", "detail": "..."}
 */
final class GenericAdapter implements InboundAdapter
{
    use VerifiesInboundSecret;

    public function parse(Request $request, ?string $secret): InboundSignal
    {
        $this->verifySharedSecret($request, $secret);

        $payload = $this->decode($request);
        $status = strtolower(trim((string) ($payload['status'] ?? '')));
        $state = match ($status) {
            'firing', 'down' => InboundState::FIRING,
            'resolved', 'up' => InboundState::RESOLVED,
            default => throw new InvalidInboundPayload('Unsupported inbound status.'),
        };

        $title = $this->firstText($payload, 'title');

        if ($title === null) {
            throw new InvalidInboundPayload('The inbound payload has no title.');
        }

        return new InboundSignal($state, $title, $this->firstText($payload, 'detail'));
    }
}
