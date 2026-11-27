<?php

namespace Features\Monitoring\Shared\Support\Inbound;

use Illuminate\Http\Request;

/**
 * Grafana unified alerting webhooks. A notification can contain several
 * alerts, so the group is firing when any alert is firing.
 */
final class GrafanaAdapter implements InboundAdapter
{
    use VerifiesInboundSecret;

    public function parse(Request $request, ?string $secret): InboundSignal
    {
        $signature = $request->header('X-Grafana-Alerting-Signature');

        if ($secret !== null && is_string($signature) && $signature !== '') {
            $this->verifyHmac(
                $request, $secret, 'X-Grafana-Alerting-Signature', 'X-Grafana-Alerting-Timestamp'
            );
        } else {
            $this->verifySharedSecret($request, $secret);
        }

        $payload = $this->decode($request);
        $alerts = $payload['alerts'] ?? null;

        if (! is_array($alerts) || $alerts === [] || array_is_list($alerts) === false) {
            throw new InvalidInboundPayload('The Grafana payload has no alerts array.');
        }

        $firing = null;

        foreach ($alerts as $alert) {
            $status = is_array($alert) ? strtolower((string) ($alert['status'] ?? '')) : '';

            if (! in_array($status, ['firing', 'resolved'], true)) {
                throw new InvalidInboundPayload('Unsupported Grafana alert status.');
            }

            if ($status === 'firing' && $firing === null) {
                $firing = $alert;
            }
        }

        $state = $firing === null ? InboundState::RESOLVED : InboundState::FIRING;
        $alert = $firing ?? $alerts[0];
        $labels = is_array($alert['labels'] ?? null) ? $alert['labels'] : [];
        $annotations = is_array($alert['annotations'] ?? null) ? $alert['annotations'] : [];

        $title = $this->firstText($labels, 'alertname')
            ?? $this->firstText($payload, 'title')
            ?? 'Grafana alert';
        $detail = $this->firstText($annotations, 'description', 'summary')
            ?? $this->firstText($payload, 'message');

        return new InboundSignal($state, $title, $detail);
    }
}
