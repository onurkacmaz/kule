<?php

namespace Features\StatusPage\Shared\Support\CustomDomains;

/**
 * A custom domain as the hosting provider sees it.
 */
final readonly class ProvisionedDomain
{
    /**
     * @param  list<array{type: string, name: string, value: string}>  $records  DNS records the provider asks for
     */
    public function __construct(
        public string $id,
        public bool $ready,
        public bool $failed = false,
        public array $records = [],
    ) {}
}
