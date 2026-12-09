<?php

namespace Features\Monitoring\Shared\Support\Reports;

use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\Incident;

/**
 * A run of calendar days in a timezone, as two UTC moments: the start of the
 * first day and the end of the last one, or now when the range reaches today.
 */
final class Period
{
    /**
     * @param  list<string>  $dates  the local dates, Y-m-d, oldest first
     */
    private function __construct(
        public readonly CarbonImmutable $start,
        public readonly CarbonImmutable $end,
        public readonly array $dates,
        private readonly string $timezone,
        private readonly CarbonImmutable $now,
    ) {}

    public static function of(CarbonImmutable $from, CarbonImmutable $to, string $timezone, CarbonImmutable $now): self
    {
        $first = CarbonImmutable::parse($from->toDateString(), $timezone)->startOfDay();
        $last = CarbonImmutable::parse($to->toDateString(), $timezone)->startOfDay();
        $dates = [];

        for ($day = $first; $day->lessThanOrEqualTo($last); $day = $day->addDay()) {
            $dates[] = $day->toDateString();
        }

        return new self($first->utc(), $last->addDay()->utc()->min($now), $dates, $timezone, $now);
    }

    /** The same number of days, right before this period. */
    public function previous(): self
    {
        $first = CarbonImmutable::parse($this->dates[0], $this->timezone);

        return self::of($first->subDays(count($this->dates)), $first->subDay(), $this->timezone, $this->now);
    }

    /** @var array<string, self> */
    private array $days = [];

    /** One of this period's days, as a period of its own. */
    public function day(string $date): self
    {
        $day = CarbonImmutable::parse($date, $this->timezone);

        return $this->days[$date] ??= self::of($day, $day, $this->timezone, $this->now);
    }

    public function firstDate(): string
    {
        return $this->dates[0];
    }

    public function lastDate(): string
    {
        return $this->dates[count($this->dates) - 1];
    }

    public function contains(string $date): bool
    {
        return $date >= $this->firstDate() && $date <= $this->lastDate();
    }

    /** Elapsed seconds: a range reaching today counts up to now. */
    public function seconds(): int
    {
        return max(0, $this->end->getTimestamp() - $this->start->getTimestamp());
    }

    public function started(Incident $incident): bool
    {
        $at = $incident->started_at->getTimestamp();

        return $at >= $this->start->getTimestamp() && $at < $this->end->getTimestamp();
    }

    /** Seconds of the incident that fall inside the period; an open one runs until now. */
    public function overlap(Incident $incident): int
    {
        $from = max($incident->started_at->getTimestamp(), $this->start->getTimestamp());
        $to = min(($incident->resolved_at ?? $this->now)->getTimestamp(), $this->end->getTimestamp());

        return max(0, $to - $from);
    }
}
