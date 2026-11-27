<?php

namespace Features\Monitoring\Shared\Support;

use Carbon\CarbonImmutable;

class IcalendarWriter
{
    /**
     * @param  iterable<array{uid: string, start: CarbonImmutable, end: CarbonImmutable, summary: string, description: ?string}>  $events
     */
    public function render(string $calendarName, iterable $events): string
    {
        $timestamp = CarbonImmutable::now('UTC')->format('Ymd\THis\Z');
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//Kule//On-call//EN',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:'.$this->escape($calendarName),
        ];

        foreach ($events as $event) {
            array_push($lines,
                'BEGIN:VEVENT',
                'UID:'.$this->escape($event['uid']),
                'DTSTAMP:'.$timestamp,
                'DTSTART:'.$event['start']->utc()->format('Ymd\THis\Z'),
                'DTEND:'.$event['end']->utc()->format('Ymd\THis\Z'),
                'SUMMARY:'.$this->escape($event['summary']),
            );

            if ($event['description'] !== null) {
                $lines[] = 'DESCRIPTION:'.$this->escape($event['description']);
            }

            $lines[] = 'END:VEVENT';
        }

        $lines[] = 'END:VCALENDAR';
        $calendar = '';

        foreach ($lines as $line) {
            $calendar .= implode("\r\n", $this->fold($line))."\r\n";
        }

        return $calendar;
    }

    private function escape(string $value): string
    {
        return strtr($value, [
            "\r\n" => '\\n',
            "\r" => '\\n',
            "\n" => '\\n',
            '\\' => '\\\\',
            ';' => '\\;',
            ',' => '\\,',
        ]);
    }

    /**
     * @return list<string>
     */
    private function fold(string $line): array
    {
        $lines = [];
        $prefix = '';
        $limit = 75;

        while (strlen($line) > $limit) {
            $chunk = mb_strcut($line, 0, $limit, 'UTF-8');
            $lines[] = $prefix.$chunk;
            $line = substr($line, strlen($chunk));
            $prefix = ' ';
            $limit = 74;
        }

        $lines[] = $prefix.$line;

        return $lines;
    }
}
