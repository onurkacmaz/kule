<?php

namespace Features\Monitoring\Shared\Support\Inbound;

use InvalidArgumentException;

final class InboundAdapters
{
    public static function for(string $provider): InboundAdapter
    {
        return match ($provider) {
            'sentry' => new SentryAdapter,
            'grafana' => new GrafanaAdapter,
            'datadog' => new DatadogAdapter,
            'generic' => new GenericAdapter,
            default => throw new InvalidArgumentException("Unknown inbound provider [{$provider}]."),
        };
    }
}
