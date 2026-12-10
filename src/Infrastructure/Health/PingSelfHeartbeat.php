<?php

namespace Infrastructure\Health;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;

/**
 * Pings Kule's own heartbeat monitor. The scheduler dispatches it every
 * minute onto the default queue, the same queue the checks run on, so the
 * ping arrives only while both the scheduler and the queue worker are alive.
 * A backlog shows up too: the ping arrives late and the heartbeat goes down.
 */
class PingSelfHeartbeat implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    // A ping that waited in the queue longer than the heartbeat interval is
    // worthless: the next minute's job is already behind it.
    public int $tries = 1;

    public function handle(): void
    {
        $url = config('services.self_monitoring.heartbeat_url');

        if (! filled($url)) {
            return;
        }

        // A failed ping is not an error worth recording: the missed heartbeat
        // is itself the alert, and a down API would otherwise flood the failed
        // jobs table once a minute. The short timeout keeps a hung API from
        // holding the worker that the checks also run on.
        try {
            Http::timeout(5)->connectTimeout(3)->get($url);
        } catch (ConnectionException) {
            // Missed heartbeat: Kule raises the alert when the grace runs out.
        }
    }
}
