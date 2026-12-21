<?php

use Carbon\CarbonImmutable;
use Features\Monitoring\Infrastructure\Eloquent\Models\OnCallSchedule;
use Features\Monitoring\Shared\Tests\Support\MonitoringFixtures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-27 09:00:00', 'UTC'));
    config(['site.host' => 'kule.watch']);
    [$this->owner, $this->organization] = MonitoringFixtures::organization();
    $this->alice = MonitoringFixtures::member($this->organization);
    $this->alice->forceFill(['name' => 'Alice'])->save();
    $this->bob = MonitoringFixtures::member($this->organization);
    $this->bob->forceFill(['name' => 'Bob'])->save();
    $this->carol = MonitoringFixtures::member($this->organization);
    $this->carol->forceFill(['name' => 'Carol'])->save();
    $this->schedule = OnCallSchedule::query()->create([
        'organization_id' => $this->organization->id,
        'name' => 'Primary',
        'rotation' => 'daily',
        'starts_at' => now()->subHour(),
        'participants' => [$this->alice->id, $this->bob->id],
    ]);
    $this->token = $this->schedule->icalToken();
    $this->feed = "/api/v1/public/on-call-schedules/{$this->token}/calendar.ics";
});

test('returns text calendar with shifts', function (): void {
    $uid = $this->schedule->id.'-'.now()->subHour()->getTimestamp().'@kule.watch';

    $this->get($this->feed)
        ->assertOk()
        ->assertSee('BEGIN:VCALENDAR', false)
        ->assertSee('SUMMARY:On call: Alice', false)
        ->assertSee('SUMMARY:On call: Bob', false)
        ->assertSee('UID:'.$uid, false)
        ->assertSee('DTSTART:'.now()->subHour()->format('Ymd\THis\Z'), false)
        ->assertSee('DTEND:'.now()->addHours(23)->format('Ymd\THis\Z'), false)
        ->assertSee('END:VCALENDAR', false);
});

test('unknown token returns 404', function (): void {
    $this->get('/api/v1/public/on-call-schedules/'.str_repeat('x', 64).'/calendar.ics')->assertNotFound();
});

test('rotated token stops working', function (): void {
    $this->actingAs($this->owner, 'sanctum')
        ->withHeader('X-Organization-Id', $this->organization->id)
        ->postJson("/api/v1/on-call-schedules/{$this->schedule->id}/ical-token")
        ->assertOk();

    // The API serves the feed on its own route; the url it hands out may be the frontend's proxy address.
    $newFeed = "/api/v1/public/on-call-schedules/{$this->schedule->fresh()->ical_token}/calendar.ics";

    $this->get($this->feed)->assertNotFound();
    $this->get($newFeed)->assertOk();
});

test('user filter keeps only that persons shifts', function (): void {
    $response = $this->get($this->feed.'?user='.$this->bob->id)->assertOk();

    expect($response->getContent())->toContain('SUMMARY:On call: Bob')
        ->not->toContain('SUMMARY:On call: Alice');
});

test('override replaces original shift', function (): void {
    $start = now()->subHour();
    $end = now()->addHours(23);
    $this->schedule->overrides()->create([
        'organization_id' => $this->organization->id,
        'user_id' => $this->carol->id,
        'starts_at' => $start,
        'ends_at' => $end,
    ]);
    $uid = $this->schedule->id.'-'.$start->getTimestamp().'@kule.watch';

    $content = $this->get($this->feed)->assertOk()->getContent();
    preg_match('/BEGIN:VEVENT\r\nUID:'.preg_quote($uid, '/').'\r\n.*?END:VEVENT/s', $content, $matches);

    expect($matches)->toHaveCount(1)
        ->and($matches[0])->toContain('SUMMARY:On call: Carol')
        ->not->toContain('SUMMARY:On call: Alice');
});

test('schedule without members returns empty calendar', function (): void {
    $this->schedule->forceFill(['participants' => []])->save();

    $content = $this->get($this->feed)->assertOk()->getContent();

    expect($content)->toContain("BEGIN:VCALENDAR\r\n")
        ->toContain("END:VCALENDAR\r\n")
        ->not->toContain('BEGIN:VEVENT');
});

test('deactivated organization returns 404', function (): void {
    $this->organization->forceFill(['is_active' => false])->save();

    $this->get($this->feed)->assertNotFound();
});

test('content type is text calendar', function (): void {
    $response = $this->get($this->feed)
        ->assertOk()
        ->assertHeader('Content-Type', 'text/calendar; charset=utf-8')
        ->assertHeader('Content-Disposition', 'inline; filename="on-call.ics"');

    // Symfony orders cache directives when serializing the header.
    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=300');
});

test('deleted schedule returns 404', function (): void {
    $this->schedule->delete();

    $this->get($this->feed)->assertNotFound();
});

test('a participant who no longer exists never leaks their id into the feed', function (): void {
    $removedId = (string) Str::uuid();
    $this->schedule->forceFill(['participants' => [$this->alice->id, $removedId]])->save();
    $this->travelTo(CarbonImmutable::parse('2026-11-28 09:00:00', 'UTC'));

    $content = $this->get($this->feed)->assertOk()->getContent();

    expect($content)->toContain('SUMMARY:On call: Unknown member')
        ->not->toContain($removedId);
});

test('a schedule in a non-UTC time zone still writes every shift in UTC, in step with the timeline', function (): void {
    $this->schedule->forceFill([
        'timezone' => 'Europe/Berlin',
        'starts_at' => CarbonImmutable::parse('2026-03-27 08:00:00', 'UTC'),
    ])->save();
    $this->travelTo(CarbonImmutable::parse('2026-03-29 12:00:00', 'UTC'));

    $content = $this->get($this->feed)->assertOk()->getContent();
    $shifts = $this->schedule->fresh()->timeline(5, CarbonImmutable::parse('2026-03-27 08:00:00', 'UTC'));

    expect($content)->not->toContain('TZID');

    foreach ($shifts as $shift) {
        expect($content)
            ->toContain('DTSTART:'.$shift['starts_at']->utc()->format('Ymd\THis\Z')."\r\n")
            ->toContain('DTEND:'.$shift['ends_at']->utc()->format('Ymd\THis\Z')."\r\n");
    }
});

test('shift crossing a DST change uses UTC times', function (): void {
    $start = CarbonImmutable::parse('2026-03-28 09:00:00', 'UTC');
    $this->schedule->forceFill(['starts_at' => $start])->save();
    $this->travelTo(CarbonImmutable::parse('2026-03-29 12:00:00', 'UTC'));

    $content = $this->get($this->feed)->assertOk()->getContent();
    $uid = $this->schedule->id.'-'.$start->getTimestamp().'@kule.watch';
    preg_match('/BEGIN:VEVENT\r\nUID:'.preg_quote($uid, '/').'\r\n.*?END:VEVENT/s', $content, $matches);

    expect($matches)->toHaveCount(1)
        ->and($matches[0])->toContain("DTSTART:20260328T090000Z\r\n")
        ->toContain("DTEND:20260329T090000Z\r\n")
        ->not->toContain('DTSTART;TZID');
});

test('event ids carry the host of the instance', function (): void {
    config(['site.host' => 'status.example.org']);
    $uid = $this->schedule->id.'-'.now()->subHour()->getTimestamp().'@status.example.org';

    $this->get($this->feed)->assertOk()->assertSee('UID:'.$uid, false);
});
