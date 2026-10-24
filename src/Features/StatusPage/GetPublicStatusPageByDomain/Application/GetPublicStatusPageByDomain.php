<?php

namespace Features\StatusPage\GetPublicStatusPageByDomain\Application;

class GetPublicStatusPageByDomain
{
    public function __construct(
        public string $domain,
    ) {}
}
