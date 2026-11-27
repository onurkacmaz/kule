<?php

use Carbon\CarbonImmutable;
use Features\StatusPage\Shared\Support\AtomFeedWriter;
use Tests\TestCase;

uses(TestCase::class);

function atomEntry(string $id = 'tag:kule.watch,2026:incident-1', string $title = 'API incident', ?CarbonImmutable $updated = null): array
{
    return [
        'id' => $id,
        'title' => $title,
        'url' => 'https://status.example.com/incidents/1?a=1&b=2',
        'updated' => $updated ?? CarbonImmutable::parse('2026-11-27 10:00:00', 'Europe/Berlin'),
        'published' => CarbonImmutable::parse('2026-11-27 08:30:00', 'Europe/Berlin'),
        'summary' => 'Investigating <failed> requests & retries 🔍',
    ];
}

it('escapes text and urls while preserving valid utf8', function (): void {
    $xml = AtomFeedWriter::render(
        'Acme & Partners <Status> 🚀',
        'https://status.example.com/feed.atom?a=1&b=2',
        'https://status.example.com/?a=1&b=2',
        [atomEntry(title: 'API <degraded> & slow 🐢')],
    );

    $feed = simplexml_load_string($xml);
    expect($feed)->not->toBeFalse()
        ->and($xml)->toContain('Acme &amp; Partners &lt;Status&gt; 🚀')
        ->toContain('API &lt;degraded&gt; &amp; slow 🐢')
        ->toContain('Investigating &lt;failed&gt; requests &amp; retries 🔍')
        ->toContain('https://status.example.com/incidents/1?a=1&amp;b=2');

    $entry = $feed->children('http://www.w3.org/2005/Atom')->entry[0];
    expect((string) $entry->title)->toBe('API <degraded> & slow 🐢')
        ->and((string) $entry->summary)->toBe('Investigating <failed> requests & retries 🔍');
});

it('renders an empty feed with no entries and a stable updated date', function (): void {
    $arguments = ['Acme Status', 'https://status.example.com/feed.atom', 'https://status.example.com', []];

    $first = AtomFeedWriter::render(...$arguments);
    $second = AtomFeedWriter::render(...$arguments);
    $feed = simplexml_load_string($first)->children('http://www.w3.org/2005/Atom');

    expect($first)->toBe($second)
        ->and($feed->entry)->toHaveCount(0)
        ->and((string) $feed->updated)->toBe('1970-01-01T00:00:00Z')
        ->and((string) $feed->id)->toBe('https://status.example.com')
        ->and((string) $feed->author->name)->toBe('Acme Status');
});

it('keeps entry ids stable when titles and update dates change', function (): void {
    $first = AtomFeedWriter::render('Acme', 'https://status.example.com/feed.atom', 'https://status.example.com', [
        atomEntry(title: 'Original title', updated: CarbonImmutable::parse('2026-11-27 10:00:00 UTC')),
    ]);
    $second = AtomFeedWriter::render('Acme', 'https://status.example.com/feed.atom', 'https://status.example.com', [
        atomEntry(title: 'Edited title', updated: CarbonImmutable::parse('2026-11-27 11:00:00 UTC')),
    ]);

    $firstEntry = simplexml_load_string($first)->children('http://www.w3.org/2005/Atom')->entry[0];
    $secondEntry = simplexml_load_string($second)->children('http://www.w3.org/2005/Atom')->entry[0];

    expect((string) $firstEntry->id)->toBe('tag:kule.watch,2026:incident-1')
        ->and((string) $secondEntry->id)->toBe((string) $firstEntry->id)
        ->and((string) $secondEntry->title)->toBe('Edited title')
        ->and((string) $secondEntry->updated)->not->toBe((string) $firstEntry->updated);
});

it('formats entry and feed dates as iso8601 utc', function (): void {
    $xml = AtomFeedWriter::render(
        'Acme',
        'https://status.example.com/feed.atom',
        'https://status.example.com',
        [atomEntry()],
    );

    $feed = simplexml_load_string($xml)->children('http://www.w3.org/2005/Atom');
    $entry = $feed->entry[0];

    expect((string) $feed->updated)->toBe('2026-11-27T09:00:00Z')
        ->and((string) $entry->updated)->toBe('2026-11-27T09:00:00Z')
        ->and((string) $entry->published)->toBe('2026-11-27T07:30:00Z');
});
