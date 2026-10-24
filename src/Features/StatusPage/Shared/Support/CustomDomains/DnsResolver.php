<?php

namespace Features\StatusPage\Shared\Support\CustomDomains;

/**
 * DNS lookups of the custom domain checks; bound in the container so tests
 * can replace it.
 */
class DnsResolver
{
    /**
     * The TXT records of the host, each joined into one string.
     *
     * @return list<string>
     */
    public function txt(string $host): array
    {
        $records = @dns_get_record($host, DNS_TXT) ?: [];

        $values = [];

        foreach ($records as $record) {
            $value = isset($record['entries']) ? implode('', (array) $record['entries']) : ($record['txt'] ?? null);

            if (is_string($value)) {
                $values[] = trim($value, " \"\t\n\r");
            }
        }

        return $values;
    }
}
