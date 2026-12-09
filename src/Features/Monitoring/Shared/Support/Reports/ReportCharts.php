<?php

namespace Features\Monitoring\Shared\Support\Reports;

/**
 * The few charts of the printed report, drawn as inline SVG strings (the PDF
 * renders without JavaScript). The colors are the app's light theme: the
 * series blue for data, the status colors only where a color means a state.
 */
final class ReportCharts
{
    public const string INK = '#1c1c1c';

    public const string MUTED = '#6e6e6e';

    public const string GRID = '#e8e8e8';

    public const string SERIES = '#257de0';

    public const string UP = '#2e9a50';

    public const string UP_LIGHT = '#82c296';

    public const string DEGRADED = '#c99a1c';

    public const string DOWN = '#d23a2e';

    public const string EMPTY = '#d9d9d9';

    /**
     * Daily availability as a 2px line over a 10% wash, with the SLO target
     * as a reference line when there is one.
     *
     * @param  list<array{date: string, uptime_percentage: float|null}>  $daily
     */
    public function uptime(array $daily, ?float $target, int $width = 700, int $height = 190): string
    {
        $values = array_values(array_filter(array_column($daily, 'uptime_percentage'), fn ($value) => $value !== null));

        if ($values === [] || count($daily) < 2) {
            return '';
        }

        $low = min([...$values, ...($target === null ? [] : [$target])]);
        $floor = max(0, floor(($low - max(0.05, (100 - $low) * 0.25)) * 10) / 10);
        $left = 46;
        $right = 8;
        $top = 10;
        $bottom = 24;
        $plotWidth = $width - $left - $right;
        $plotHeight = $height - $top - $bottom;
        $count = count($daily);

        $x = fn (int $index) => $left + $plotWidth * $index / ($count - 1);
        $y = fn (float $value) => $top + $plotHeight * (100 - $value) / max(0.001, 100 - $floor);

        $svg = [];

        foreach ([100, ($floor + 100) / 2, $floor] as $tick) {
            $ty = round($y($tick), 1);
            $svg[] = sprintf('<line x1="%d" x2="%d" y1="%s" y2="%s" stroke="%s" stroke-width="1"/>', $left, $width - $right, $ty, $ty, self::GRID);
            $svg[] = sprintf('<text x="%d" y="%s" font-size="9" fill="%s" text-anchor="end" dominant-baseline="central">%s%%</text>', $left - 6, $ty, self::MUTED, e(rtrim(rtrim(number_format($tick, 2, '.', ''), '0'), '.')));
        }

        if ($target !== null) {
            $ty = round($y($target), 1);
            $svg[] = sprintf('<line x1="%d" x2="%d" y1="%s" y2="%s" stroke="%s" stroke-width="1" stroke-dasharray="4 3"/>', $left, $width - $right, $ty, $ty, self::MUTED);
        }

        // One path per run of days with data: a day without checks is a gap, not a zero.
        foreach ($this->runs($daily) as $run) {
            $points = array_map(fn (int $index) => round($x($index), 1).','.round($y((float) $daily[$index]['uptime_percentage']), 1), $run);
            $baseline = round($y($floor), 1);
            $svg[] = sprintf(
                '<path d="M%s,%s L%s L%s,%s Z" fill="%s" fill-opacity="0.1"/>',
                round($x($run[0]), 1), $baseline, implode(' L', $points), round($x(end($run)), 1), $baseline, self::SERIES,
            );
            $svg[] = sprintf('<polyline points="%s" fill="none" stroke="%s" stroke-width="2" stroke-linejoin="round" stroke-linecap="round"/>', implode(' ', $points), self::SERIES);

            if (count($run) === 1) {
                [$cx, $cy] = explode(',', $points[0]);
                $svg[] = sprintf('<circle cx="%s" cy="%s" r="4" fill="%s" stroke="#ffffff" stroke-width="2"/>', $cx, $cy, self::SERIES);
            }
        }

        foreach ([0, intdiv($count - 1, 2), $count - 1] as $index) {
            $anchor = $index === 0 ? 'start' : ($index === $count - 1 ? 'end' : 'middle');
            $svg[] = sprintf('<text x="%s" y="%d" font-size="9" fill="%s" text-anchor="%s">%s</text>', round($x($index), 1), $height - 6, self::MUTED, $anchor, e($daily[$index]['date']));
        }

        return sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d" role="img">%s</svg>', $width, $height, $width, $height, implode('', $svg));
    }

    /**
     * A row of day cells, colored like the app's uptime bars: 99.9% and
     * more, 98%, 95%, below, and no data.
     *
     * @param  list<float|null>  $daily
     */
    public function strip(array $daily, int $width = 150, int $height = 14): string
    {
        $count = max(1, count($daily));
        $gap = $count > 60 ? 0.5 : 1;
        $cell = ($width - $gap * ($count - 1)) / $count;
        $rects = [];

        foreach ($daily as $index => $value) {
            $rects[] = sprintf(
                '<rect x="%s" y="0" width="%s" height="%d" rx="1" fill="%s"/>',
                round($index * ($cell + $gap), 2), round(max(0.5, $cell), 2), $height, self::stateColor($value),
            );
        }

        return sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d">%s</svg>', $width, $height, $width, $height, implode('', $rects));
    }

    /** "45s", "12m", "3h 20m", "2d 4h"; negative values keep their sign. */
    public static function duration(?int $seconds): string
    {
        if ($seconds === null) {
            return '–';
        }

        $sign = $seconds < 0 ? '−' : '';
        $seconds = abs($seconds);

        $text = match (true) {
            $seconds < 60 => "{$seconds}s",
            $seconds < 3600 => intdiv($seconds, 60).'m',
            $seconds < 86400 => trim(intdiv($seconds, 3600).'h '.(intdiv($seconds % 3600, 60) ?: '').(intdiv($seconds % 3600, 60) ? 'm' : '')),
            default => trim(intdiv($seconds, 86400).'d '.(intdiv($seconds % 86400, 3600) ?: '').(intdiv($seconds % 86400, 3600) ? 'h' : '')),
        };

        return $sign.$text;
    }

    public static function percent(?float $value, int $decimals = 3): string
    {
        return $value === null ? '–' : rtrim(rtrim(number_format($value, $decimals, '.', ','), '0'), '.').'%';
    }

    public static function ms(?int $value): string
    {
        return $value === null ? '–' : number_format($value, 0, '.', ',').' ms';
    }

    public static function stateColor(?float $uptime): string
    {
        return match (true) {
            $uptime === null => self::EMPTY,
            $uptime >= 99.9 => self::UP,
            $uptime >= 98 => self::UP_LIGHT,
            $uptime >= 95 => self::DEGRADED,
            default => self::DOWN,
        };
    }

    /**
     * @param  list<array{uptime_percentage: float|null}>  $daily
     * @return list<list<int>>
     */
    private function runs(array $daily): array
    {
        $runs = [];
        $current = [];

        foreach ($daily as $index => $day) {
            if ($day['uptime_percentage'] === null) {
                if ($current !== []) {
                    $runs[] = $current;
                }
                $current = [];

                continue;
            }

            $current[] = $index;
        }

        if ($current !== []) {
            $runs[] = $current;
        }

        return $runs;
    }
}
