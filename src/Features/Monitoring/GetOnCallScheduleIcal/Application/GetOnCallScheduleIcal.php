<?php

namespace Features\Monitoring\GetOnCallScheduleIcal\Application;

class GetOnCallScheduleIcal
{
    public function __construct(
        public string $token,
        public ?string $userId = null,
    ) {}
}
