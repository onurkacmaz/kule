<?php

namespace Features\Monitoring\Shared\Support;

use Illuminate\Http\Client\Response;
use Illuminate\Validation\Rule;

/**
 * Conditions a response must meet, besides its status and keyword:
 *
 *   {"source": "body",          "comparison": "not_contains", "target": "error"}
 *   {"source": "json",          "property": "$.status", "comparison": "equals", "target": "ok"}
 *   {"source": "header",        "property": "Content-Type", "comparison": "contains", "target": "json"}
 *   {"source": "response_time", "comparison": "less_than", "target": "800"}
 */
final class ResponseAssertions
{
    public const array SOURCES = ['body', 'json', 'header', 'status', 'response_time'];

    public const array COMPARISONS = ['equals', 'not_equals', 'contains', 'not_contains', 'matches', 'less_than', 'greater_than', 'exists'];

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'assertions' => ['sometimes', 'nullable', 'array', 'max:10'],
            'assertions.*.source' => ['required', Rule::in(self::SOURCES)],
            'assertions.*.property' => ['nullable', 'string', 'max:255', 'required_if:assertions.*.source,json,header'],
            'assertions.*.comparison' => ['required', Rule::in(self::COMPARISONS)],
            'assertions.*.target' => ['nullable', 'string', 'max:1000', 'required_unless:assertions.*.comparison,exists'],
        ];
    }

    /**
     * The first assertion the response fails, described, or null when all hold.
     *
     * @param  list<array{source: string, property?: string|null, comparison: string, target?: string|null}>  $assertions
     */
    public static function firstFailure(array $assertions, Response $response, int $responseTimeMs): ?string
    {
        $json = null;

        foreach ($assertions as $assertion) {
            $source = $assertion['source'];
            $property = $assertion['property'] ?? null;
            $target = (string) ($assertion['target'] ?? '');

            [$found, $actual] = match ($source) {
                'body' => [true, $response->body()],
                'status' => [true, (string) $response->status()],
                'response_time' => [true, (string) $responseTimeMs],
                'header' => [$response->header((string) $property) !== '', $response->header((string) $property)],
                'json' => self::jsonValue($json ??= (array) ($response->json() ?? []), (string) $property),
            };

            if (! self::holds($assertion['comparison'], $found, $actual, $target)) {
                $subject = $property ? "{$source} {$property}" : $source;
                $shown = $found ? '"'.mb_strimwidth((string) $actual, 0, 80, '…').'"' : 'missing';

                return "Assertion failed: {$subject} {$assertion['comparison']} \"{$target}\" (got {$shown}).";
            }
        }

        return null;
    }

    private static function holds(string $comparison, bool $found, ?string $actual, string $target): bool
    {
        if ($comparison === 'exists') {
            return $found;
        }

        if (! $found) {
            return in_array($comparison, ['not_equals', 'not_contains'], true);
        }

        $actual = (string) $actual;

        return match ($comparison) {
            'equals' => $actual === $target,
            'not_equals' => $actual !== $target,
            'contains' => str_contains($actual, $target),
            'not_contains' => ! str_contains($actual, $target),
            'matches' => @preg_match(self::pattern($target), $actual) === 1,
            'less_than' => is_numeric($actual) && is_numeric($target) && (float) $actual < (float) $target,
            'greater_than' => is_numeric($actual) && is_numeric($target) && (float) $actual > (float) $target,
            default => false,
        };
    }

    public static function pattern(string $regex): string
    {
        return '~'.str_replace('~', '\~', $regex).'~u';
    }

    /**
     * A value of the JSON body by a simple path: $.data.items[0].status
     *
     * @return array{0: bool, 1: string|null}
     */
    public static function jsonValue(array $data, string $path): array
    {
        $path = preg_replace('/^\$\.?/', '', trim($path));
        $value = $data;

        foreach (preg_split('/\.|(?=\[)/', (string) $path, -1, PREG_SPLIT_NO_EMPTY) as $segment) {
            $key = preg_match('/^\[(\d+)\]$/', $segment, $matches) ? (int) $matches[1] : $segment;

            if (! is_array($value) || ! array_key_exists($key, $value)) {
                return [false, null];
            }

            $value = $value[$key];
        }

        return [true, match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            is_array($value) => json_encode($value),
            default => (string) $value,
        }];
    }
}
