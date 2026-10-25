<?php

namespace Features\Monitoring\Shared\Support\Expirations;

use Carbon\CarbonImmutable;
use Infrastructure\Security\Support\UrlGuard;
use RuntimeException;

/**
 * Reads the TLS certificate a host presents. Bound in the container so tests
 * can replace it.
 */
class CertificateInspector
{
    /**
     * @return array{expires_at: CarbonImmutable, issuer: string|null}
     *
     * @throws RuntimeException
     */
    public function inspect(string $host, int $port = 443, int $timeout = 10): array
    {
        $ip = $this->publicAddress($host);

        $context = stream_context_create(['ssl' => [
            'capture_peer_cert' => true,
            'peer_name' => $host,
            'SNI_enabled' => true,
            // Expired or untrusted certificates are reported by the checks; read them anyway.
            'verify_peer' => false,
            'verify_peer_name' => false,
        ]]);

        $target = str_contains($ip, ':') ? "[{$ip}]" : $ip;
        $client = @stream_socket_client("ssl://{$target}:{$port}", $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context);

        if ($client === false) {
            throw new RuntimeException(trim("TLS connection failed: {$error}") ?: 'TLS connection failed.');
        }

        $certificate = stream_context_get_params($client)['options']['ssl']['peer_certificate'] ?? null;
        fclose($client);

        $parsed = $certificate ? openssl_x509_parse($certificate) : false;

        if (! is_array($parsed) || ! isset($parsed['validTo_time_t'])) {
            throw new RuntimeException('The certificate could not be read.');
        }

        $issuer = $parsed['issuer']['O'] ?? $parsed['issuer']['CN'] ?? null;

        return [
            'expires_at' => CarbonImmutable::createFromTimestampUTC((int) $parsed['validTo_time_t']),
            'issuer' => is_array($issuer) ? implode(', ', $issuer) : $issuer,
        ];
    }

    /**
     * Connect to the address checked by the SSRF guard, not to whatever the
     * host resolves to a moment later.
     */
    private function publicAddress(string $host): string
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
            $ips = array_values(array_filter(array_map(fn (array $record) => $record['ip'] ?? $record['ipv6'] ?? null, $records)));
        }

        if ($ips === []) {
            throw new RuntimeException('The host does not resolve.');
        }

        foreach ($ips as $ip) {
            if (! UrlGuard::isPublicIp($ip) && ! config('security.allow_private_urls', false)) {
                throw new RuntimeException('The host is not a public address.');
            }
        }

        return $ips[0];
    }
}
