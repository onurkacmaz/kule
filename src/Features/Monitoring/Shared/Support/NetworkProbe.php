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
     * Where the ping executable is looked for besides PATH, which PHP-FPM
     * usually clears.
     */
    private const array BINARY_DIRS = ['/usr/local/sbin', '/usr/local/bin', '/usr/sbin', '/usr/bin', '/sbin', '/bin'];

    private const int ICMP = 1;

    private const int ICMPV6 = 58;

    /**
     * How the server sends pings: "socket" (an unprivileged ICMP socket of
     * the sockets extension, allowed by net.ipv4.ping_group_range), "binary"
     * (the ping executable), or null when it cannot.
     */
    public static function pingMethod(): ?string
    {
        if (self::canOpenIcmpSocket()) {
            return 'socket';
        }

        return self::pingBinary() !== null ? 'binary' : null;
    }

    public static function pingAvailable(): bool
    {
        return self::pingMethod() !== null;
    }

    /**
     * The ping executable, or null when the server has none or cannot run
     * processes.
     */
    public static function pingBinary(): ?string
    {
        $binary = (string) config('monitoring.ping_binary', 'ping');

        if ($binary === '' || ! self::canRunProcesses()) {
            return null;
        }

        if (str_contains($binary, '/')) {
            return is_executable($binary) ? $binary : null;
        }

        return (new ExecutableFinder)->find($binary, null, self::BINARY_DIRS);
    }

    public static function canOpenIcmpSocket(bool $ipv6 = false): bool
    {
        if (! config('monitoring.ping_sockets', true) || ! function_exists('socket_create')) {
            return false;
        }

        $socket = @socket_create($ipv6 ? AF_INET6 : AF_INET, SOCK_DGRAM, $ipv6 ? self::ICMPV6 : self::ICMP);

        if ($socket === false) {
            return false;
        }

        socket_close($socket);

        return true;
    }

    public static function canRunProcesses(): bool
    {
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return function_exists('proc_open') && ! in_array('proc_open', $disabled, true);
    }

    public function ping(string $host, int $timeout): CheckResult
    {
        $ip = $this->publicAddress($host);

        if ($ip === null) {
            return CheckResult::down('The host is not a public address or does not resolve.');
        }

        // The resolved address is pinged, so the host cannot resolve to
        // another address between the check above and the request.
        $reply = match (self::pingMethod()) {
            'socket' => $this->socketPing($ip, $timeout),
            'binary' => $this->binaryPing((string) self::pingBinary(), $ip, $timeout),
            default => null,
        };

        if ($reply === null) {
            return CheckResult::down('Ping is not available on the checking server.');
        }

        [$replied, $milliseconds] = $reply;

        return $replied
            ? CheckResult::up(null, $milliseconds)
            : CheckResult::down("No reply to ping from {$ip}.", null, $milliseconds);
    }

    /**
     * Whether the datagram is the echo reply to our request. Linux hands back the
     * ICMP message alone; BSD and macOS put the IPv4 header in front of it, which
     * starts with the version in the high nibble (4) where an echo reply (type 0)
     * has zeros, so the two cannot be mistaken for each other.
     */
    public static function isEchoReply(string $datagram, bool $ipv6, int $sequence): bool
    {
        if (! $ipv6 && $datagram !== '' && (ord($datagram[0]) >> 4) === 4) {
            $datagram = substr($datagram, (ord($datagram[0]) & 0x0F) * 4);
        }

        if (strlen($datagram) < 8) {
            return false;
        }

        $reply = unpack('Ctype/Ccode/nchecksum/nid/nsequence', $datagram);

        return $reply['type'] === ($ipv6 ? 129 : 0) && $reply['sequence'] === $sequence;
    }

    /**
     * One echo request through an unprivileged ICMP socket: the kernel sets
     * the identifier (and the ICMPv6 checksum) and hands back the reply
     * without its IP header.
     *
     * @return array{0: bool, 1: int} whether it replied, milliseconds
     */
    protected function socketPing(string $ip, int $timeout): array
    {
        $ipv6 = str_contains($ip, ':');
        $startedAt = hrtime(true);
        $elapsed = fn () => (int) round((hrtime(true) - $startedAt) / 1_000_000);
        $socket = @socket_create($ipv6 ? AF_INET6 : AF_INET, SOCK_DGRAM, $ipv6 ? self::ICMPV6 : self::ICMP);

        if ($socket === false) {
            return [false, 0];
        }

        try {
            $sequence = random_int(1, 0xFFFF);
            $packet = pack('CCnnn', $ipv6 ? 128 : 8, 0, 0, 0, $sequence).'kule';

            if (! $ipv6) {
                $packet = substr_replace($packet, pack('n', self::checksum($packet)), 2, 2);
            }

            socket_set_option($socket, SOL_SOCKET, SO_RCVTIMEO, ['sec' => $timeout, 'usec' => 0]);

            if (@socket_sendto($socket, $packet, strlen($packet), 0, $ip, 0) === false) {
                return [false, $elapsed()];
            }

            // Other replies may arrive on the socket: wait for ours.
            while ($elapsed() < $timeout * 1000) {
                $from = '';
                $port = 0;

                if (@socket_recvfrom($socket, $buffer, 1500, 0, $from, $port) === false || strlen((string) $buffer) < 8) {
                    break;
                }

                if (self::isEchoReply((string) $buffer, $ipv6, $sequence)) {
                    return [true, max(1, $elapsed())];
                }
            }

            return [false, $elapsed()];
        } finally {
            socket_close($socket);
        }
    }

    /**
     * @return array{0: bool, 1: int} whether it replied, milliseconds
     */
    protected function binaryPing(string $binary, string $ip, int $timeout): array
    {
        [$exitCode, $output, $elapsed] = $this->runPing($binary, $ip, $timeout);

        if ($exitCode !== 0) {
            return [false, $elapsed];
        }

        // "time=12.3 ms" in the reply line; the process run time otherwise.
        return [true, preg_match('/time[=<]\s*([\d.]+)\s*ms/i', $output, $matches) ? (int) round((float) $matches[1]) : $elapsed];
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

    /**
     * The internet checksum of an ICMP message.
     */
    private static function checksum(string $data): int
    {
        if (strlen($data) % 2 === 1) {
            $data .= "\0";
        }

        $sum = array_sum(unpack('n*', $data));

        while ($sum >> 16) {
            $sum = ($sum & 0xFFFF) + ($sum >> 16);
        }

        return ~$sum & 0xFFFF;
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

    public function smtp(string $host, int $port, string $security, int $timeout): CheckResult
    {
        $ip = $this->publicAddress($host);

        if ($ip === null) {
            return CheckResult::down('The host is not a public address or does not resolve.');
        }

        $startedAt = hrtime(true);
        $elapsed = fn (): int => (int) round((hrtime(true) - $startedAt) / 1_000_000);
        $target = str_contains($ip, ':') ? "[{$ip}]" : $ip;
        $transport = $security === 'tls' ? 'ssl' : 'tcp';
        $context = stream_context_create(['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'peer_name' => $host,
            'SNI_enabled' => true,
        ]]);
        $socket = @stream_socket_client("{$transport}://{$target}:{$port}", $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context);

        if ($socket === false) {
            return CheckResult::down(trim("Connection to SMTP port {$port} failed: {$error}"), null, $elapsed());
        }

        try {
            stream_set_timeout($socket, $timeout);
            [$code, $response] = $this->smtpResponse($socket);

            if ($code !== 220) {
                return CheckResult::down($code === null ? 'The SMTP banner could not be read.' : "SMTP banner rejected: {$response}", null, $elapsed());
            }

            if (! $this->smtpWrite($socket, 'EHLO '.$this->ehloName()."\r\n")) {
                return CheckResult::down('The SMTP EHLO command could not be sent.', null, $elapsed());
            }

            [$code, $response] = $this->smtpResponse($socket);

            if ($code !== 250) {
                return CheckResult::down($code === null ? 'The SMTP EHLO response could not be read.' : "SMTP EHLO rejected: {$response}", null, $elapsed());
            }

            if ($security === 'starttls' && preg_match('/^250[ -]STARTTLS(?:[ \t]|$)/mi', $response)) {
                if (! $this->smtpWrite($socket, "STARTTLS\r\n")) {
                    return CheckResult::down('The SMTP STARTTLS command could not be sent.', null, $elapsed());
                }

                [$code, $response] = $this->smtpResponse($socket);

                if ($code !== 220) {
                    return CheckResult::down($code === null ? 'The SMTP STARTTLS response could not be read.' : "SMTP STARTTLS rejected: {$response}", null, $elapsed());
                }

                if (@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT) !== true) {
                    return CheckResult::down('The SMTP TLS handshake failed.', null, $elapsed());
                }

                // SMTP requires a new EHLO after the TLS handshake.
                if (! $this->smtpWrite($socket, 'EHLO '.$this->ehloName()."\r\n")) {
                    return CheckResult::down('The SMTP EHLO command after STARTTLS could not be sent.', null, $elapsed());
                }

                [$code, $response] = $this->smtpResponse($socket);

                if ($code !== 250) {
                    return CheckResult::down($code === null ? 'The SMTP EHLO response after STARTTLS could not be read.' : "SMTP EHLO after STARTTLS rejected: {$response}", null, $elapsed());
                }
            }

            if (! $this->smtpWrite($socket, "QUIT\r\n")) {
                return CheckResult::down('The SMTP QUIT command could not be sent.', null, $elapsed());
            }

            return CheckResult::up(null, $elapsed());
        } finally {
            fclose($socket);
        }
    }

    public function udp(string $host, int $port, ?string $payloadHex, ?string $expectHex, int $timeout): CheckResult
    {
        $ip = $this->publicAddress($host);

        if ($ip === null) {
            return CheckResult::down('The host is not a public address or does not resolve.');
        }

        $payload = $payloadHex === null || $payloadHex === '' ? "\0" : @hex2bin($payloadHex);
        $expected = $expectHex === null || $expectHex === '' ? null : @hex2bin($expectHex);

        if ($payload === false || ($expectHex !== null && $expectHex !== '' && $expected === false)) {
            return CheckResult::down('The UDP payload or expected response is not valid hexadecimal.');
        }

        $startedAt = hrtime(true);
        $elapsed = fn (): int => (int) round((hrtime(true) - $startedAt) / 1_000_000);
        $target = str_contains($ip, ':') ? "[{$ip}]" : $ip;
        $socket = @stream_socket_client("udp://{$target}:{$port}", $errno, $error, $timeout);

        if ($socket === false) {
            return CheckResult::down(trim("Connection to UDP port {$port} failed: {$error}"), null, $elapsed());
        }

        try {
            stream_set_timeout($socket, $timeout);

            if (@fwrite($socket, $payload) !== strlen($payload)) {
                return CheckResult::down('The UDP datagram could not be sent.', null, $elapsed());
            }

            error_clear_last();
            $reply = @fread($socket, 4096);
            $metadata = stream_get_meta_data($socket);

            if ($reply === false) {
                if ($metadata['timed_out']) {
                    return $expected === null
                        ? CheckResult::up(null, $elapsed())
                        : CheckResult::down('No UDP response received.', null, $elapsed());
                }

                $error = error_get_last()['message'] ?? 'unknown socket error';

                return CheckResult::down("UDP receive failed: {$error}", null, $elapsed());
            }

            if ($expected !== null && ! hash_equals($expected, $reply)) {
                return CheckResult::down(sprintf('Unexpected UDP response: expected %s, got %s.', bin2hex($expected), bin2hex($reply)), null, $elapsed());
            }

            return CheckResult::up(null, $elapsed());
        } finally {
            fclose($socket);
        }
    }

    /**
     * Read one SMTP reply, including all lines of a multiline reply.
     *
     * @param  resource  $socket
     * @return array{0: int|null, 1: string}
     */
    private function smtpResponse($socket): array
    {
        $lines = [];
        $code = null;

        for ($lineNumber = 0; $lineNumber < 100; $lineNumber++) {
            $line = fgets($socket, 4096);

            if ($line === false) {
                return [null, implode("\n", $lines)];
            }

            $line = rtrim($line, "\r\n");
            $lines[] = $line;

            if (! preg_match('/^(\d{3})([ -])/', $line, $matches)) {
                return [null, implode("\n", $lines)];
            }

            $code ??= (int) $matches[1];

            if ($matches[2] === ' ') {
                return [$code, implode("\n", $lines)];
            }
        }

        return [null, implode("\n", $lines)];
    }

    /**
     * @param  resource  $socket
     */
    private function smtpWrite($socket, string $command): bool
    {
        $written = 0;
        $length = strlen($command);

        while ($written < $length) {
            $bytes = @fwrite($socket, substr($command, $written));

            if ($bytes === false || $bytes === 0) {
                return false;
            }

            $written += $bytes;
        }

        return true;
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

    public function publicAddress(string $host): ?string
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

    /**
     * This instance's name in the SMTP greeting: its host, or an address
     * literal (RFC 5321 4.1.3) when it runs on a bare IP address.
     */
    private function ehloName(): string
    {
        $host = (string) config('site.host');

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return "[IPv6:{$host}]";
        }

        return filter_var($host, FILTER_VALIDATE_IP) ? "[{$host}]" : $host;
    }
}
