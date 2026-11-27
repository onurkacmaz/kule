<?php

namespace Features\Monitoring\Shared\Support\Inbound;

use Illuminate\Http\Request;

/**
 * Secret checks shared by the provider adapters. Signatures are computed over
 * the raw body, never over a re-encoded copy of the JSON.
 */
trait VerifiesInboundSecret
{
    /**
     * @return array<string, mixed>
     */
    protected function decode(Request $request): array
    {
        try {
            $payload = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new InvalidInboundPayload('The inbound payload is not valid JSON.');
        }

        if (! is_array($payload) || array_is_list($payload)) {
            throw new InvalidInboundPayload('The inbound payload must be a JSON object.');
        }

        return $payload;
    }

    protected function firstText(array $data, string ...$keys): ?string
    {
        foreach ($keys as $key) {
            $value = $data[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        return null;
    }

    protected function verifyHmac(Request $request, ?string $secret, string $header, ?string $timestampHeader = null): void
    {
        if ($secret === null) {
            return;
        }

        $signature = $request->header($header);
        $timestamp = $timestampHeader === null ? null : $request->header($timestampHeader);
        $body = ($timestamp === null || $timestamp === '' ? '' : $timestamp.':').$request->getContent();
        $expected = hash_hmac('sha256', $body, $secret);

        if (! is_string($signature) || ! hash_equals($expected, $signature)) {
            throw new InvalidInboundSignature;
        }
    }

    /**
     * Providers that cannot sign webhooks send the shared secret in a header
     * the customer configures, or as the password of HTTP basic auth.
     */
    protected function verifySharedSecret(Request $request, ?string $secret): void
    {
        if ($secret === null) {
            return;
        }

        $provided = $request->header('X-Kule-Secret');

        if (is_string($provided) && hash_equals($secret, $provided)) {
            return;
        }

        $password = $request->getPassword();

        if (! is_string($password) || ! hash_equals($secret, $password)) {
            throw new InvalidInboundSignature;
        }
    }
}
