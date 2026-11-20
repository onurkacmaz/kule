<?php

namespace Features\StatusPage\TlsAllowed\Application;

use Features\StatusPage\Infrastructure\Eloquent\Models\StatusPage;
use Features\StatusPage\Shared\Enums\CustomDomainStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Caddy's on-demand TLS `ask` check: may a certificate be issued for this host?
 *
 * Only for the custom domain of a status page that is being set up or live,
 * otherwise anyone could point a name at the server and make it request
 * certificates. Internal: the public proxy does not route /internal/*, and a
 * shared token guards it as well.
 */
class TlsAllowedController
{
    public function __invoke(Request $request): Response
    {
        $expected = (string) config('status_pages.custom_domains.tls_ask_token');

        if ($expected === '' || ! hash_equals($expected, (string) $request->query('token'))) {
            return response('', 403);
        }

        $domain = $this->normalise((string) $request->query('domain'));

        $allowed = $domain !== '' && StatusPage::query()
            ->where('custom_domain', $domain)
            ->whereIn('custom_domain_status', [CustomDomainStatus::PROVISIONING->value, CustomDomainStatus::ACTIVE->value])
            ->exists();

        return response('', $allowed ? 200 : 404);
    }

    private function normalise(string $host): string
    {
        return rtrim(strtolower(preg_replace('/:\d+$/', '', trim($host))), '.');
    }
}
