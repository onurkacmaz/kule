<?php

namespace Features\Monitoring\Shared\Support;

use Infrastructure\Security\Support\UrlGuard;

/**
 * TCP and DNS checks. Bound in the container so tests can replace the
 * network calls.
 */
class NetworkProbe
{
    public function tcp(string $host, int $port, int $timeout): CheckResult
    {
        $ip = $this->publicAddress($host);

        if ($ip === null) {
            return CheckResult::down('The host is not a public address or does not resolve.');
        }

        $startedAt = hrtime(true);
        $target = str_contains($ip, ':') ? "[{$ip}]" : $ip;
        $socket = @stream_socket_client("tcp://{$target}:{$port}", $errno, $error, $timeout);
        $elapsed = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        if ($socket === false) {
            return CheckResult::down(trim("Connection to port {$port} failed: {$error}"), null, $elapsed);
        }

        fclose($socket);

        return CheckResult::up(null, $elapsed);
    }

    /**
     * @return list<string> the values of the host's records of the type
     */
    public function records(string $host, string $type): array
    {
        $records = @dns_get_record($host, constant('DNS_'.$type)) ?: [];

        return array_values(array_filter(array_map(fn (array $record) => match ($type) {
            'A' => $record['ip'] ?? null,
            'AAAA' => $record['ipv6'] ?? null,
            'TXT' => isset($record['entries']) ? implode('', (array) $record['entries']) : ($record['txt'] ?? null),
            default => isset($record['target']) ? rtrim($record['target'], '.') : null,
        }, $records)));
    }

    public function dns(string $host, string $type, ?string $expected): CheckResult
    {
        $startedAt = hrtime(true);
        $values = $this->records($host, $type);
        $elapsed = (int) round((hrtime(true) - $startedAt) / 1_000_000);

        if ($values === []) {
            return CheckResult::down("No {$type} record found for {$host}.", null, $elapsed);
        }

        if ($expected !== null && $expected !== '') {
            $wanted = strtolower(rtrim($expected, '.'));
            $found = collect($values)->contains(fn (string $value) => str_contains(strtolower($value), $wanted));

            if (! $found) {
                return CheckResult::down(sprintf('The %s records of %s do not contain "%s" (found %s).', $type, $host, $expected, mb_strimwidth(implode(', ', $values), 0, 200, '…')), null, $elapsed);
            }
        }

        return CheckResult::up(null, $elapsed);
    }

    private function publicAddress(string $host): ?string
    {
        $ips = filter_var($host, FILTER_VALIDATE_IP)
            ? [$host]
            : [...$this->records($host, 'A'), ...$this->records($host, 'AAAA')];

        if ($ips === []) {
            return null;
        }

        foreach ($ips as $ip) {
            if (! UrlGuard::isPublicIp($ip) && ! config('security.allow_private_urls', false)) {
                return null;
            }
        }

        return $ips[0];
    }
}
