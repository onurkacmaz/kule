<?php

namespace Features\StatusPage\GetStatusPageFeed\Application;

final readonly class GetStatusPageFeed
{
    public function __construct(public string $slug) {}
}
