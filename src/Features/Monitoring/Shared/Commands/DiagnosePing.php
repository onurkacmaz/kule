<?php

namespace Features\Monitoring\Shared\Commands;

use Features\Monitoring\Shared\Support\NetworkProbe;
use Illuminate\Console\Command;

/**
 * Tells why ping monitors are or are not offered on this server, and pings a
 * host with the method in use. Run it where the checks run (the workers).
 */
class DiagnosePing extends Command
{
    protected $signature = 'monitors:diagnose-ping {host=1.1.1.1 : A public host to ping}';

    protected $description = 'Show how this server can send pings for ping monitors';

    public function handle(NetworkProbe $probe): int
    {
        $groupRange = @file_get_contents('/proc/sys/net/ipv4/ping_group_range');
        $user = function_exists('posix_getegid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '?').' (gid '.posix_getegid().')' : '?';

        $this->table(['Check', 'Result'], [
            ['sockets extension', function_exists('socket_create') ? 'loaded' : 'missing'],
            ['MONITORING_PING_SOCKETS', config('monitoring.ping_sockets', true) ? 'on' : 'off'],
            ['net.ipv4.ping_group_range', $groupRange === false ? 'unknown' : trim($groupRange)],
            ['PHP user', $user],
            ['ICMP socket (IPv4)', NetworkProbe::canOpenIcmpSocket() ? 'works' : 'refused'],
            ['ICMP socket (IPv6)', NetworkProbe::canOpenIcmpSocket(true) ? 'works' : 'refused'],
            ['proc_open', NetworkProbe::canRunProcesses() ? 'allowed' : 'disabled'],
            ['ping executable', NetworkProbe::pingBinary() ?? 'not found'],
            ['Method in use', NetworkProbe::pingMethod() ?? 'none: ping monitors are not offered'],
        ]);

        if (! NetworkProbe::pingAvailable()) {
            $this->warn('Install the sockets extension and allow the PHP group in net.ipv4.ping_group_range, or install the ping executable (iputils-ping).');

            return self::FAILURE;
        }

        $result = $probe->ping((string) $this->argument('host'), 3);

        if (! $result->isUp()) {
            $this->error((string) $result->error);

            return self::FAILURE;
        }

        $this->info("Reply from {$this->argument('host')} in {$result->responseTimeMs} ms.");

        return self::SUCCESS;
    }
}
