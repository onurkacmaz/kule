<?php

namespace Features\StatusPage\Shared\Support;

use Carbon\CarbonImmutable;
use XMLWriter;

/**
 * Writes a small Atom 1.0 feed without turning visitor supplied text into markup.
 */
final class AtomFeedWriter
{
    private const string NAMESPACE = 'http://www.w3.org/2005/Atom';

    /**
     * @param  iterable<array{id: string, title: string, url: string, updated: CarbonImmutable, published: ?CarbonImmutable, summary: string}>  $entries
     */
    public static function render(string $title, string $selfUrl, string $siteUrl, iterable $entries): string
    {
        $entries = is_array($entries) ? array_values($entries) : iterator_to_array($entries, false);
        $updated = array_reduce(
            $entries,
            fn (?CarbonImmutable $latest, array $entry): CarbonImmutable => $latest === null || $entry['updated']->greaterThan($latest)
                ? $entry['updated']
                : $latest,
        ) ?? CarbonImmutable::createFromTimestampUTC(0);

        $xml = new XMLWriter;
        $xml->openMemory();
        $xml->startDocument('1.0', 'UTF-8');
        $xml->setIndent(true);
        $xml->setIndentString('  ');
        $xml->startElementNS(null, 'feed', self::NAMESPACE);
        $xml->writeElement('id', $siteUrl);
        $xml->writeElement('title', $title);
        self::link($xml, $selfUrl, 'self', 'application/atom+xml');
        self::link($xml, $siteUrl, 'alternate');
        $xml->writeElement('updated', self::date($updated));
        $xml->startElement('author');
        $xml->writeElement('name', $title);
        $xml->endElement();

        foreach ($entries as $entry) {
            $xml->startElement('entry');
            $xml->writeElement('id', $entry['id']);
            $xml->writeElement('title', $entry['title']);
            self::link($xml, $entry['url'], 'alternate');
            $xml->writeElement('updated', self::date($entry['updated']));

            if ($entry['published'] !== null) {
                $xml->writeElement('published', self::date($entry['published']));
            }

            $xml->writeElement('summary', $entry['summary']);
            $xml->endElement();
        }

        $xml->endElement();
        $xml->endDocument();

        return $xml->outputMemory();
    }

    private static function link(XMLWriter $xml, string $url, string $relation, ?string $type = null): void
    {
        $xml->startElement('link');
        $xml->writeAttribute('rel', $relation);
        $xml->writeAttribute('href', $url);

        if ($type !== null) {
            $xml->writeAttribute('type', $type);
        }

        $xml->endElement();
    }

    private static function date(CarbonImmutable $date): string
    {
        return $date->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
