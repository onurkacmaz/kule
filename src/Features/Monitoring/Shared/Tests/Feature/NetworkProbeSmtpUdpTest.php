<?php

use Features\Monitoring\Infrastructure\Eloquent\Models\Monitor;
use Features\Monitoring\Shared\Support\CheckResult;
use Features\Monitoring\Shared\Support\MonitorProbe;
use Features\Monitoring\Shared\Support\NetworkProbe;
use Illuminate\Support\Str;
use Tests\TestCase;

// No database on purpose: these tests fork a fake server, and a forked child that exits closes the
// database connection it inherited, which breaks the parent's transaction on PostgreSQL (as in CI).
uses(TestCase::class);

function loopbackNetworkProbe(): NetworkProbe
{
    return new class extends NetworkProbe
    {
        public function publicAddress(string $host): ?string
        {
            return '127.0.0.1';
        }
    };
}

function smtpTestServer(string $banner): array
{
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    expect($server)->not->toBeFalse($error);
    $port = (int) parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT);
    $commands = tempnam(sys_get_temp_dir(), 'kule-smtp-');
    $pid = pcntl_fork();

    if ($pid === 0) {
        $client = stream_socket_accept($server, 3);

        if ($client !== false) {
            fwrite($client, $banner."\r\n");

            if (str_starts_with($banner, '220')) {
                $ehlo = fgets($client);
                fwrite($client, "250-localhost\r\n250 OK\r\n");
                $quit = fgets($client);
                fwrite($client, "221 bye\r\n");
                file_put_contents($commands, $ehlo.$quit);
            }

            fclose($client);
        }

        fclose($server);
        exit(0);
    }

    fclose($server);

    return [$port, $pid, $commands];
}

function udpTestServer(?string $reply, string $receivedFile): array
{
    $server = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
    expect($server)->not->toBeFalse($error);
    $port = (int) parse_url('udp://'.stream_socket_get_name($server, false), PHP_URL_PORT);
    $pid = pcntl_fork();

    if ($pid === 0) {
        $peer = '';
        $payload = stream_socket_recvfrom($server, 1024, 0, $peer);
        file_put_contents($receivedFile, (string) $payload);

        if ($reply !== null) {
            stream_socket_sendto($server, $reply, 0, $peer);
        }

        fclose($server);
        exit(0);
    }

    fclose($server);

    return [$port, $pid];
}

it('accepts a 220 smtp banner and sets the response time', function (): void {
    config(['site.host' => 'kule.watch']);
    [$port, $pid, $commands] = smtpTestServer('220 ok');

    $result = loopbackNetworkProbe()->smtp('smtp.test', $port, 'none', 2);
    pcntl_waitpid($pid, $status);

    expect($result->isUp())->toBeTrue()
        ->and($result->responseTimeMs)->toBeInt()
        ->and(file_get_contents($commands))->toBe("EHLO kule.watch\r\nQUIT\r\n");

    unlink($commands);
});

it('greets the smtp server with the host of the instance', function (): void {
    config(['site.host' => 'status.example.org']);
    [$port, $pid, $commands] = smtpTestServer('220 ok');

    loopbackNetworkProbe()->smtp('smtp.test', $port, 'none', 2);
    pcntl_waitpid($pid, $status);

    expect(file_get_contents($commands))->toBe("EHLO status.example.org\r\nQUIT\r\n");

    unlink($commands);
});

it('greets the smtp server with an address literal when the instance runs on an ip', function (string $host, string $greeting): void {
    config(['site.host' => $host]);
    [$port, $pid, $commands] = smtpTestServer('220 ok');

    loopbackNetworkProbe()->smtp('smtp.test', $port, 'none', 2);
    pcntl_waitpid($pid, $status);

    expect(file_get_contents($commands))->toBe("EHLO {$greeting}\r\nQUIT\r\n");

    unlink($commands);
})->with([
    'ipv4' => ['192.168.1.5', '[192.168.1.5]'],
    'ipv6' => ['2001:db8::1', '[IPv6:2001:db8::1]'],
]);

it('rejects a 554 smtp banner with its text', function (): void {
    [$port, $pid, $commands] = smtpTestServer('554 no service');

    $result = loopbackNetworkProbe()->smtp('smtp.test', $port, 'none', 2);
    pcntl_waitpid($pid, $status);

    expect($result->isUp())->toBeFalse()
        ->and($result->error)->toContain('554 no service');

    unlink($commands);
});

it('reports an smtp connection failure', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    $port = (int) parse_url('tcp://'.stream_socket_get_name($server, false), PHP_URL_PORT);
    fclose($server);

    $result = loopbackNetworkProbe()->smtp('smtp.test', $port, 'none', 1);

    expect($result->isUp())->toBeFalse()
        ->and($result->error)->toContain('Connection to SMTP port '.$port.' failed');
});

it('accepts a matching udp reply', function (): void {
    $received = tempnam(sys_get_temp_dir(), 'kule-udp-');
    [$port, $pid] = udpTestServer('ping', $received);

    $result = loopbackNetworkProbe()->udp('udp.test', $port, bin2hex('ping'), bin2hex('ping'), 2);
    pcntl_waitpid($pid, $status);

    expect($result->isUp())->toBeTrue()
        ->and(file_get_contents($received))->toBe('ping');

    unlink($received);
});

it('rejects a wrong udp reply', function (): void {
    $received = tempnam(sys_get_temp_dir(), 'kule-udp-');
    [$port, $pid] = udpTestServer('pong', $received);

    $result = loopbackNetworkProbe()->udp('udp.test', $port, bin2hex('ping'), bin2hex('ping'), 2);
    pcntl_waitpid($pid, $status);

    expect($result->isUp())->toBeFalse()
        ->and($result->error)->toContain('Unexpected UDP response');

    unlink($received);
});

it('accepts no udp reply when no response is expected', function (): void {
    $received = tempnam(sys_get_temp_dir(), 'kule-udp-');
    [$port, $pid] = udpTestServer(null, $received);

    $result = loopbackNetworkProbe()->udp('udp.test', $port, null, null, 1);
    pcntl_waitpid($pid, $status);

    expect($result->isUp())->toBeTrue()
        ->and(file_get_contents($received))->toBe("\0");

    unlink($received);
});

it('routes smtp and udp monitors through the network probe', function (): void {
    $this->app->instance(NetworkProbe::class, new class extends NetworkProbe
    {
        public function smtp(string $host, int $port, string $security, int $timeout): CheckResult
        {
            return CheckResult::up(null, 15);
        }

        public function udp(string $host, int $port, ?string $payloadHex, ?string $expectHex, int $timeout): CheckResult
        {
            return CheckResult::up(null, 16);
        }
    });

    $probe = app(MonitorProbe::class);

    // A fixed organization id: left to itself the factory inserts an organization even for make(), and
    // without RefreshDatabase that row would stay behind and break other tests that count organizations.
    $organizationId = (string) Str::uuid();

    expect($probe->probe(Monitor::factory()->make(['organization_id' => $organizationId, 'type' => 'smtp', 'host' => 'smtp.test', 'port' => 25]))->responseTimeMs)->toBe(15)
        ->and($probe->probe(Monitor::factory()->make(['organization_id' => $organizationId, 'type' => 'udp', 'host' => 'udp.test', 'port' => 53]))->responseTimeMs)->toBe(16);
});
