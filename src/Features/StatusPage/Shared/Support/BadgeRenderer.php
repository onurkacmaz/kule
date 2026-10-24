<?php

namespace Features\StatusPage\Shared\Support;

/**
 * Shield-style SVG badges: a grey label and a coloured value.
 */
final class BadgeRenderer
{
    public const array COLORS = [
        'green' => '#2da44e',
        'yellow' => '#bf8700',
        'orange' => '#e16f24',
        'red' => '#cf222e',
        'blue' => '#0969da',
        'grey' => '#6e7781',
    ];

    public static function render(string $label, string $value, string $color): string
    {
        $labelWidth = self::width($label);
        $valueWidth = self::width($value);
        $total = $labelWidth + $valueWidth;
        $labelX = $labelWidth / 2;
        $valueX = $labelWidth + $valueWidth / 2;
        $fill = self::COLORS[$color] ?? self::COLORS['grey'];
        $label = htmlspecialchars($label, ENT_XML1 | ENT_QUOTES);
        $value = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES);

        return <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="{$total}" height="20" role="img" aria-label="{$label}: {$value}">
<title>{$label}: {$value}</title>
<clipPath id="r"><rect width="{$total}" height="20" rx="3"/></clipPath>
<g clip-path="url(#r)"><rect width="{$labelWidth}" height="20" fill="#555"/><rect x="{$labelWidth}" width="{$valueWidth}" height="20" fill="{$fill}"/></g>
<g fill="#fff" text-anchor="middle" font-family="Verdana,Geneva,DejaVu Sans,sans-serif" font-size="11">
<text x="{$labelX}" y="14">{$label}</text><text x="{$valueX}" y="14">{$value}</text>
</g>
</svg>
SVG;
    }

    private static function width(string $text): int
    {
        // Verdana 11px averages about 6.5px per character, plus padding.
        return (int) ceil(mb_strlen($text) * 6.5) + 12;
    }
}
