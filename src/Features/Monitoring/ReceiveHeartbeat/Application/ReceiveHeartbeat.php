<?php

namespace Features\Monitoring\ReceiveHeartbeat\Application;

class ReceiveHeartbeat
{
    /**
     * @param  string  $event  "start", "finish" (the plain URL) or "fail"
     * @param  int|null  $exitCode  the job's exit code; anything but 0 is a failure
     */
    public function __construct(
        public string $token,
        public ?string $ip,
        public string $event = 'finish',
        public ?int $exitCode = null,
    ) {}
}
