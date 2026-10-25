<?php

namespace Features\Monitoring\Shared\Alerting;

use Features\Monitoring\Shared\Enums\AlertKind;

/**
 * An alert written out in one language, ready for a channel to format.
 */
final readonly class AlertMessage
{
    /**
     * @param  array<string, string>  $facts  label => value
     */
    public function __construct(
        public AlertKind $kind,
        public string $title,
        public string $summary,
        public array $facts,
        public ?string $link,
        public string $linkLabel,
        public string $dedupKey,
        public string $locale = 'en',
        // Acknowledges the incident without signing in (outages and escalations).
        public ?string $acknowledgeLink = null,
        public string $acknowledgeLabel = 'Acknowledge',
    ) {}

    public function severity(): string
    {
        return $this->kind->severity();
    }

    public function isResolution(): bool
    {
        return $this->kind->isResolution();
    }

    /**
     * Hex colour of the severity, for chat cards.
     */
    public function color(): string
    {
        return match ($this->severity()) {
            'critical' => '#E5484D',
            'warning' => '#F5A524',
            'success' => '#30A46C',
            default => '#0090FF',
        };
    }

    /**
     * Title, summary and facts as plain text lines.
     */
    public function plainText(bool $withLink = true): string
    {
        $lines = [$this->title, $this->summary];

        foreach ($this->facts as $label => $value) {
            $lines[] = "{$label}: {$value}";
        }

        if ($withLink && $this->link) {
            $lines[] = $this->link;
        }

        return implode("\n", $lines);
    }
}
