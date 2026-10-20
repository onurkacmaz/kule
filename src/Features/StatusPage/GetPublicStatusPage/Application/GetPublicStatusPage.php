<?php

namespace Features\StatusPage\GetPublicStatusPage\Application;

class GetPublicStatusPage
{
    public function __construct(
        public string $slug,
    ) {}
}
