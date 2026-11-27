<?php

namespace Features\Monitoring\Shared\Support;

use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Infrastructure\Security\Support\UrlGuard;
use Throwable;

/**
 * Sends one HTTP request specification, checking every redirect hop for SSRF.
 */
final class HttpStepClient
{
    public const int MAX_REDIRECTS = 5;

    /**
     * @param  array{method: string, url: string, headers?: array<string, string>|null, body?: string|null, auth?: array<string, mixed>|null, follow_redirects?: bool}  $spec
     */
    public function send(array $spec, int $timeoutSeconds): Response|CheckResult
    {
        $url = (string) $spec['url'];
        $method = strtoupper((string) $spec['method']);
        $startedAt = hrtime(true);

        for ($hop = 0; ; $hop++) {
            // DNS may have changed since the monitor was saved, and redirects
            // may lead anywhere: refuse private networks before every request.
            if ($url === '' || ! UrlGuard::isAllowed($url)) {
                return CheckResult::down('The URL is not a public http(s) address.', null, $this->elapsed($startedAt));
            }

            try {
                $response = $this->sendRequest($spec, $method, $url, $timeoutSeconds);
            } catch (ConnectionException $exception) {
                return CheckResult::down('Connection failed: '.$exception->getMessage(), null, $this->elapsed($startedAt));
            } catch (Throwable $exception) {
                return CheckResult::down('Request failed: '.$exception->getMessage(), null, $this->elapsed($startedAt));
            }

            $location = $response->header('Location');

            if (! ($spec['follow_redirects'] ?? false) || ! $response->redirect() || $location === '' || $hop >= self::MAX_REDIRECTS) {
                break;
            }

            $url = (string) UriResolver::resolve(new Uri($url), new Uri($location));

            // Like browsers: 303, and 301/302 after a POST, continue with GET.
            if ($response->status() === 303 || (in_array($response->status(), [301, 302], true) && $method === 'POST')) {
                $method = 'GET';
            }
        }

        return $response;
    }

    /**
     * @param  array{method: string, url: string, headers?: array<string, string>|null, body?: string|null, auth?: array<string, mixed>|null, follow_redirects?: bool}  $spec
     */
    private function sendRequest(array $spec, string $method, string $url, int $timeoutSeconds): Response
    {
        $headers = $spec['headers'] ?? [];

        $request = Http::withUserAgent((string) config('monitoring.user_agent'))
            ->timeout($timeoutSeconds)
            ->connectTimeout(min($timeoutSeconds, 10))
            // Redirects are followed by send(), each one checked by the SSRF guard.
            ->withOptions(['allow_redirects' => false])
            ->withHeaders($headers);

        $auth = $spec['auth'] ?? [];

        if (($auth['type'] ?? null) === 'basic') {
            $request->withBasicAuth((string) ($auth['username'] ?? ''), (string) ($auth['password'] ?? ''));
        } elseif (($auth['type'] ?? null) === 'bearer') {
            $request->withToken((string) ($auth['token'] ?? ''));
        }

        $body = $spec['body'] ?? null;

        if ($body !== null && $body !== '' && ! in_array($method, ['GET', 'HEAD'], true)) {
            $type = collect($headers)->first(fn ($value, $name) => strtolower($name) === 'content-type')
                ?? (json_validate($body) ? 'application/json' : 'text/plain');

            $request->withBody($body, $type);
        }

        return $request->send($method, $url);
    }

    private function elapsed(int|float $startedAt): int
    {
        return (int) round((hrtime(true) - $startedAt) / 1_000_000);
    }
}
