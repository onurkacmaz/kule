<?php

namespace Features\Monitoring\Shared\Support;

use Infrastructure\Security\Support\UrlGuard;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * TCP, DNS and ping checks. Bound in the container so tests can replace the
 * network calls.
 */
class NetworkProbe
{
    /**
     * The ping executable, or null when the server has none.
     */
    public static function pingBinary(): ?string
    {
        $binary = (string) config('monitoring.ping_binary', 'ping');

        if ($binary === '') {
            return null;
        }

        return str_contains($binary, '/') ? (is_executable($binary) ? $binary : null) : (new ExecutableFinder)->find($binary);
    }

    public function ping(string $host, int $timeout): CheckResult
    {
        $ip = $this->publicAddress($host);

        if ($ip === null) {
            return CheckResult::down('The host is not a public address or does not resolve.');
        }

        $binary = self::pingBinary();

        if ($binary === null) {
            return CheckResult::down('Ping is not available on the checking server.');
        }

        // The resolved address is pinged, so the host cannot resolve to
        // another address between the check above and the request.
        [$exitCode, $output, $elapsed] = $this->runPing($binary, $ip, $timeout);

        if ($exitCode !== 0) {
            return CheckResult::down("No reply to ping from {$ip}.", null, $elapsed);
        }

        // "time=12.3 ms" in the reply line; the process run time otherwise.
        $time = preg_match('/time[=<]\s*([\d.]+)\s*ms/i', $output, $matches) ? (int) round((float) $matches[1]) : $elapsed;

        return CheckResult::up(null, $time);
    }

    /**
     * @return array{0: int, 1: string, 2: int} exit code, output, milliseconds
     */
    protected function runPing(string $binary, string $ip, int $timeout): array
    {
        $process = new Process([$binary, str_contains($ip, ':') ? '-6' : '-4', '-n', '-c', '1', '-W', (string) $timeout, $ip]);
        $process->setTimeout($timeout + 5);

        $startedAt = hrtime(true);

        try {
            $process->run();
        } catch (\Throwable) {
            return [1, '', (int) round((hrtime(true) - $startedAt) / 1_000_000)];
        }

        return [(int) $process->getExitCode(), $process->getOutput(), (int) round((hrtime(true) - $startedAt) / 1_000_000)];
    }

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
