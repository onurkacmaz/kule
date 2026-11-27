<?php

use Carbon\CarbonImmutable;
use Features\Monitoring\Shared\Support\IcalendarWriter;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-27 08:00:00', 'UTC'));
    $this->event = [
        'uid' => 'schedule-id-1764256800@kule.watch',
        'start' => CarbonImmutable::parse('2026-11-27 09:00:00', 'UTC'),
        'end' => CarbonImmutable::parse('2026-11-27 10:00:00', 'UTC'),
        'summary' => 'On call: Alice',
        'description' => null,
    ];
});

test('escapes text values', function (): void {
    $calendar = (new IcalendarWriter)->render('Primary', [[
        ...$this->event,
        'summary' => "On call, Alice; Ops\\West\nSecond\r\nThird",
        'description' => 'Details, first; second',
    ]]);

    expect($calendar)->toContain("SUMMARY:On call\\, Alice\\; Ops\\\\West\\nSecond\\nThird\r\n")
        ->and($calendar)->toContain("DESCRIPTION:Details\\, first\\; second\r\n");
});

test('folds long lines at 75 octets', function (): void {
    $summary = str_repeat('a', 200);
    $calendar = (new IcalendarWriter)->render('Primary', [[...$this->event, 'summary' => $summary]]);
    $start = strpos($calendar, 'SUMMARY:');
    $lines = explode("\r\n", substr($calendar, $start, strpos($calendar, "\r\nEND:VEVENT") - $start));

    expect($lines)->toHaveCount(3)
        ->and(array_map('strlen', $lines))->toBe([75, 75, 60])
        ->and($lines[1])->toStartWith(' ')
        ->and($lines[2])->toStartWith(' ')
        ->and(str_replace("\r\n ", '', $calendar))->toContain("SUMMARY:{$summary}\r\n");
});

test('never splits multibyte characters when folding', function (): void {
    $summary = str_repeat('ç', 100);
    $calendar = (new IcalendarWriter)->render('Primary', [[...$this->event, 'summary' => $summary]]);

    expect(mb_check_encoding($calendar, 'UTF-8'))->toBeTrue()
        ->and(str_replace("\r\n ", '', $calendar))->toContain("SUMMARY:{$summary}\r\n");

    foreach (explode("\r\n", $calendar) as $line) {
        expect(strlen($line))->toBeLessThanOrEqual(75);
    }
});

test('uses CRLF line endings', function (): void {
    $calendar = (new IcalendarWriter)->render('Primary', [$this->event]);

    expect(preg_match('/(?<!\r)\n/', $calendar))->toBe(0)
        ->and($calendar)->toEndWith("\r\n");
});

test('renders UTC events with stable identifiers', function (): void {
    $calendar = (new IcalendarWriter)->render('Primary', [[
        ...$this->event,
        'start' => CarbonImmutable::parse('2026-11-27 12:00:00', 'Europe/Istanbul'),
        'end' => CarbonImmutable::parse('2026-11-27 13:00:00', 'Europe/Istanbul'),
    ]]);

    expect($calendar)->toContain("UID:schedule-id-1764256800@kule.watch\r\n")
        ->and($calendar)->toContain("DTSTAMP:20261127T080000Z\r\n")
        ->and($calendar)->toContain("DTSTART:20261127T090000Z\r\n")
        ->and($calendar)->toContain("DTEND:20261127T100000Z\r\n");
});

test('renders an empty event list as a valid calendar', function (): void {
    $calendar = (new IcalendarWriter)->render('Primary', []);

    expect($calendar)->toStartWith("BEGIN:VCALENDAR\r\n")
        ->and($calendar)->toContain("PRODID:-//Kule//On-call//EN\r\n")
        ->and($calendar)->toContain("X-WR-CALNAME:Primary\r\n")
        ->and($calendar)->toEndWith("END:VCALENDAR\r\n")
        ->and(substr_count($calendar, 'BEGIN:VEVENT'))->toBe(0);
});
