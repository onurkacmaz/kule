<?php

namespace Features\Monitoring\Shared\Support\Inbound;

use Illuminate\Http\Request;

/**
 * Sentry integration-platform webhooks: issue alerts (event_alert) and metric
 * alerts (metric_alert), signed with the client secret over the raw body.
 */
final class SentryAdapter implements InboundAdapter
{
    use VerifiesInboundSecret;

    public function parse(Request $request, ?string $secret): InboundSignal
    {
        $this->verifyHmac($request, $secret, 'Sentry-Hook-Signature');

        $payload = $this->decode($request);
        $state = match ($payload['action'] ?? null) {
            // Issue alerts say "triggered"; metric alerts say "critical",
            // "warning" or "resolved".
            'triggered', 'critical', 'warning', 'created' => InboundState::FIRING,
            'resolved' => InboundState::RESOLVED,
            default => throw new InvalidInboundPayload('Unsupported Sentry alert action.'),
        };

        $data = $payload['data'] ?? null;

        if (! is_array($data)) {
            throw new InvalidInboundPayload('The Sentry payload has no data object.');
        }

        $event = is_array($data['event'] ?? null) ? $data['event'] : [];
        $rule = is_array($data['metric_alert'] ?? null) && is_array($data['metric_alert']['alert_rule'] ?? null)
            ? $data['metric_alert']['alert_rule']
            : [];

        $title = $this->firstText($data, 'description_title', 'triggered_rule')
            ?? $this->firstText($event, 'title')
            ?? $this->firstText($rule, 'name')
            ?? 'Sentry alert';
        $detail = $this->firstText($data, 'description_text') ?? $this->firstText($event, 'title');

        return new InboundSignal($state, $title, $detail);
    }
}
