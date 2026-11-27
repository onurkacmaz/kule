<?php

namespace Features\Monitoring\Shared\Support\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin wrapper around the Anthropic Messages API.
 */
final class AnthropicClient
{
    private const string ENDPOINT = 'https://api.anthropic.com/v1/messages';

    private const string VERSION = '2023-06-01';

    public function __construct(
        private readonly string $apiKey,
        private readonly string $model,
    ) {}

    public function complete(string $system, string $user, int $maxTokens): string
    {
        $apiKey = $this->apiKey;

        if ($apiKey === '') {
            throw new AiUnavailable('AI provider is not configured.');
        }

        try {
            $response = Http::withHeaders([
                'x-api-key' => $apiKey,
                'anthropic-version' => self::VERSION,
                'content-type' => 'application/json',
            ])
                ->timeout(45)
                ->connectTimeout(10)
                ->retry(1, 250, function ($exception): bool {
                    if ($exception instanceof ConnectionException) {
                        return true;
                    }

                    if ($exception instanceof RequestException && $exception->response !== null) {
                        $status = $exception->response->status();

                        return $status === 429 || $status >= 500;
                    }

                    return false;
                })
                ->post(self::ENDPOINT, [
                    'model' => $this->model,
                    'max_tokens' => $maxTokens,
                    'system' => $system,
                    'messages' => [
                        ['role' => 'user', 'content' => $user],
                    ],
                ]);
        } catch (ConnectionException|RequestException $exception) {
            Log::error('AI provider request failed', ['error' => $exception->getMessage()]);

            throw new AiUnavailable('AI provider request failed.');
        }

        if ($response->failed()) {
            Log::error('AI provider returned an error', ['status' => $response->status()]);

            throw new AiUnavailable('AI provider returned an error.');
        }

        $text = $response->json('content.0.text');

        if (! is_string($text) || trim($text) === '') {
            throw new AiUnavailable('AI provider returned an empty answer.');
        }

        $stopReason = $response->json('stop_reason');
        if ($stopReason === 'max_tokens') {
            throw new AiUnavailable('AI provider answer was truncated.');
        }

        return trim($text);
    }
}
