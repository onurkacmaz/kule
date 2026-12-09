<?php

namespace Features\Monitoring\Shared\Support;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Talks to the browser runner (the kule/browser-runner container), which loads
 * the page in headless Chromium. When the runner cannot be reached or answers
 * nonsense, the run is "unreachable": the customer's site is NOT reported
 * down over it.
 */
class BrowserRunnerClient
{
    /**
     * The queue browser checks run on, so a slow page load never delays an
     * HTTP check on the default queue.
     */
    public const string QUEUE = 'checks-browser';

    private readonly string $url;

    private readonly string $token;

    public function __construct(?string $url = null, ?string $token = null)
    {
        // Null: take the configured runner. Set explicitly in tests.
        $this->url = $url ?? (string) config('monitoring.browser.url');
        $this->token = $token ?? (string) config('monitoring.browser.token');
    }

    /**
     * Whether browser monitors can run at all: disabled by leaving
     * BROWSER_RUNNER_URL empty.
     */
    public static function available(): bool
    {
        return trim((string) config('monitoring.browser.url')) !== '';
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     */
    public function run(array $steps, int $timeoutMs): BrowserRunResult
    {
        if (! self::available()) {
            return BrowserRunResult::unreachable('The browser runner is not configured.');
        }

        $timeoutMs = min(max($timeoutMs, 1000), 60_000);

        try {
            $response = Http::withToken($this->token)
                ->acceptJson()
                // The runner's own budget, plus the round trip and the screenshot.
                ->timeout((int) ceil($timeoutMs / 1000) + 10)
                ->post(rtrim($this->url, '/').'/run', [
                    'steps' => $steps,
                    'timeoutMs' => $timeoutMs,
                ]);
        } catch (ConnectionException $exception) {
            return BrowserRunResult::unreachable('The browser runner could not be reached: '.$exception->getMessage());
        } catch (Throwable) {
            return BrowserRunResult::unreachable('The request to the browser runner failed.');
        }

        // Anything but a clean answer means the runner is broken (restarting,
        // out of memory, misconfigured token): never the customer's site.
        if (! $response->successful()) {
            return BrowserRunResult::unreachable('The browser runner answered HTTP '.$response->status().'.');
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            return BrowserRunResult::unreachable('The browser runner did not answer a run result.');
        }

        return BrowserRunResult::fromPayload($payload)
            ?? BrowserRunResult::unreachable('The browser runner answered a malformed run result.');
    }

    /**
     * Prints a self-contained HTML document (no network: the runner loads
     * nothing it references) to an A4 PDF. Null when the runner is not
     * configured, cannot be reached or does not answer a PDF.
     */
    public function pdf(string $html): ?string
    {
        if (! self::available()) {
            return null;
        }

        try {
            $response = Http::withToken($this->token)
                ->accept('application/pdf')
                ->timeout(40)
                ->post(rtrim($this->url, '/').'/pdf', ['html' => $html]);
        } catch (Throwable) {
            return null;
        }

        $body = $response->body();

        return $response->successful() && str_starts_with($body, '%PDF-') ? $body : null;
    }
}
