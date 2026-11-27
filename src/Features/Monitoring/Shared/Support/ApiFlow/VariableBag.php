<?php

namespace Features\Monitoring\Shared\Support\ApiFlow;

use Features\Monitoring\Shared\Support\ResponseAssertions;
use Illuminate\Http\Client\Response;
use RuntimeException;

final class InvalidVariableValue extends RuntimeException {}

/**
 * Values extracted during one API flow. They never leave the runner.
 */
final class VariableBag
{
    /** @param array<string, string> $values */
    public function __construct(private array $values = []) {}

    public function interpolate(string $template): string
    {
        return preg_replace_callback('/\{\{([^{}]+)\}\}/', function (array $matches): string {
            $name = trim($matches[1]);

            if (! array_key_exists($name, $this->values)) {
                throw new MissingVariable("variable `{$name}` not found");
            }

            return $this->values[$name];
        }, $template) ?? $template;
    }

    public function interpolateHeader(string $template): string
    {
        $value = $this->interpolate($template);

        if (preg_match('/[\r\n]/', $value)) {
            throw new InvalidVariableValue('variable value contains a line break');
        }

        return $value;
    }

    /** @param array{name: string, from: string, path: string} $rule */
    public function extract(Response $response, array $rule): void
    {
        $name = (string) $rule['name'];
        $value = match ($rule['from']) {
            'json' => $this->jsonValue($response, (string) $rule['path']),
            'header' => $this->headerValue($response, (string) $rule['path']),
            'body_regex' => $this->regexValue($response->body(), (string) $rule['path']),
            default => null,
        };

        if ($value === null) {
            throw new MissingVariable("variable `{$name}` not found");
        }

        $this->values[$name] = $value;
    }

    public function redact(string $value): string
    {
        $secrets = array_filter($this->values, fn (string $secret): bool => $secret !== '');
        usort($secrets, fn (string $left, string $right): int => strlen($right) <=> strlen($left));

        foreach ($secrets as $secret) {
            $value = str_replace($secret, '***', $value);
        }

        return $value;
    }

    /** @return array<string, string> */
    public function redactHeaders(array $headers): array
    {
        $redacted = [];

        foreach ($headers as $name => $value) {
            $redacted[$this->redact((string) $name)] = $this->redact((string) $value);
        }

        return $redacted;
    }

    private function jsonValue(Response $response, string $path): ?string
    {
        [$found, $value] = ResponseAssertions::jsonValue((array) ($response->json() ?? []), $path);

        return $found ? $value : null;
    }

    private function headerValue(Response $response, string $name): ?string
    {
        $value = $response->header($name);

        return $value !== '' ? $value : null;
    }

    private function regexValue(string $body, string $pattern): ?string
    {
        if (@preg_match(ResponseAssertions::pattern($pattern), $body, $matches) !== 1) {
            return null;
        }

        return $matches[1] ?? $matches[0];
    }
}
