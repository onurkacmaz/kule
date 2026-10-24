<?php

namespace Features\Monitoring\Shared\Alerting\Drivers;

use Features\Monitoring\Shared\Alerting\ChannelDeliveryFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Infrastructure\Security\Support\UrlGuard;

/**
 * Outgoing requests of the channel drivers: short timeouts, the product's
 * user agent, the SSRF guard, and failures turned into ChannelDeliveryFailed.
 */
trait SendsHttpRequests
{
    protected function http(): PendingRequest
    {
        return Http::withUserAgent((string) config('monitoring.user_agent'))
            ->timeout(10)
            ->connectTimeout(5)
            ->acceptJson()
            ->withOptions(['allow_redirects' => false]);
    }

    /**
     * @param  callable(PendingRequest): Response  $send
     *
     * @throws ChannelDeliveryFailed
     */
    protected function request(string $url, callable $send): Response
    {
        if (! UrlGuard::isAllowed($url)) {
            throw new ChannelDeliveryFailed('The URL is not a public http(s) address.');
        }

        try {
            $response = $send($this->http());
        } catch (ConnectionException $exception) {
            throw new ChannelDeliveryFailed('Connection failed: '.self::redactUrls($exception->getMessage()), previous: $exception);
        }

        if ($response->failed()) {
            $body = trim(Str::limit(strip_tags($response->body()), 200));

            throw new ChannelDeliveryFailed(trim("HTTP {$response->status()}: {$body}", ': '));
        }

        return $response;
    }

    /**
     * Webhook URLs and bot URLs are credentials: errors only keep their host.
     */
    protected static function redactUrls(string $text): string
    {
        return (string) preg_replace_callback(
            '#https?://[^\s\'"]+#i',
            fn (array $match) => (parse_url($match[0], PHP_URL_SCHEME) ?? 'https').'://'.(parse_url($match[0], PHP_URL_HOST) ?? '').'/…',
            $text,
        );
    }
}
