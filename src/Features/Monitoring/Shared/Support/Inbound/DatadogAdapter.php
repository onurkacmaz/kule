<?php

namespace Features\Monitoring\Shared\Support\Inbound;

use Illuminate\Http\Request;

/**
 * Datadog webhooks are shaped by the customer's notification message. The
 * documented default uses alert_transition and alert_title/alert_body; the
 * secret travels in a custom header or in basic auth.
 */
final class DatadogAdapter implements InboundAdapter
{
    use VerifiesInboundSecret;

    public function parse(Request $request, ?string $secret): InboundSignal
    {
        $this->verifySharedSecret($request, $secret);

        $payload = $this->decode($request);
        $transition = strtolower(trim((string) ($payload['alert_transition'] ?? $payload['status'] ?? '')));
        $state = match (true) {
            in_array($transition, ['triggered', 're-triggered', 'warn', 're-warn', 'no data', 're-no data', 'renotify', 'alert', 'warning'], true) => InboundState::FIRING,
            in_array($transition, ['recovered', 'ok', 'resolved', 'success'], true) => InboundState::RESOLVED,
            default => throw new InvalidInboundPayload('Unsupported Datadog alert transition.'),
        };

        $title = $this->firstText($payload, 'alert_title', 'event_title', 'EVENT_TITLE', 'title')
            ?? 'Datadog alert';
        $detail = $this->firstText($payload, 'alert_body', 'alert_status', 'ALERT_STATUS', 'event_msg', 'text_only_msg');

        return new InboundSignal($state, $title, $detail);
    }
}
