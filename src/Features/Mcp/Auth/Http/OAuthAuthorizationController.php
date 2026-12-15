<?php

namespace Features\Mcp\Auth\Http;

use Features\Mcp\Auth\Application\AuthorizeConsent;
use Features\Mcp\Auth\Application\OAuthLoginBridge;
use Features\Mcp\Auth\Infrastructure\OAuthTransaction;
use Features\Mcp\Auth\Passport\McpPassportLifecycle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Bridge\User as PassportUser;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Http\Controllers\ConvertsPsrResponses;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

final class OAuthAuthorizationController
{
    use ConvertsPsrResponses;

    public function start(
        Request $request,
        ServerRequestInterface $psr,
        ResponseInterface $response,
        AuthorizationServer $server,
        ClientRepository $clients,
    ): Response {
        $parameters = $request->validate([
            'response_type' => ['required', 'in:code'],
            'client_id' => ['required', 'string', 'max:255'],
            'redirect_uri' => ['required', 'string', 'max:1024'],
            'code_challenge' => ['required', 'regex:/\A[A-Za-z0-9_-]{43}\z/'],
            'code_challenge_method' => ['required', 'in:S256'],
            'scope' => ['sometimes', 'in:mcp:use'],
            'state' => ['sometimes', 'string', 'max:1024'],
            'resource' => ['sometimes', 'string', 'max:512'],
        ]);
        abort_if(isset($parameters['resource']) && $parameters['resource'] !== config('kule-mcp.origin').'/mcp', 400);

        $parameters['scope'] = 'mcp:use';
        try {
            $authorization = $server->validateAuthorizationRequest($psr->withQueryParams($parameters));
        } catch (OAuthServerException $error) {
            return $this->convertResponse($error->generateHttpResponse($response));
        }

        $clientId = $authorization->getClient()->getIdentifier();
        $client = $clients->findActive($clientId);
        abort_if($client === null, 400);

        $browser = bin2hex(random_bytes(32));
        $transaction = OAuthTransaction::query()->create([
            'client_name' => $client->name,
            'browser_hash' => hash('sha256', $browser),
            'request_parameters' => $parameters,
            'expires_at' => now()->addMinutes(10),
        ]);

        return redirect()->away($this->frontendOrigin().'/mcp/authorize?'.http_build_query(['transaction' => $transaction->id]))
            ->withCookie($this->browserCookie($transaction->id, $browser, $transaction->expires_at->getTimestamp()))
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function complete(
        Request $request,
        ServerRequestInterface $psr,
        ResponseInterface $response,
        AuthorizationServer $server,
        OAuthLoginBridge $bridge,
        AuthorizeConsent $consent,
        McpPassportLifecycle $lifecycle,
    ): Response {
        abort_unless($request->headers->get('Origin') === $this->frontendOrigin(), 403);
        $data = $request->validate([
            'transaction' => ['required', 'uuid'],
            'ticket' => ['required', 'string', 'size:64'],
        ]);

        $result = DB::transaction(function () use ($request, $psr, $response, $server, $bridge, $consent, $lifecycle, $data) {
            $transaction = OAuthTransaction::query()->lockForUpdate()->findOrFail($data['transaction']);
            $browser = $request->cookie($this->cookieName($transaction->id));
            abort_unless(is_string($browser) && hash_equals($transaction->browser_hash, hash('sha256', $browser)), 403);
            abort_if($transaction->completed_at !== null || $transaction->expires_at->lte(now()) || $transaction->decision === null, 409);

            $actor = $bridge->consume($transaction->id, $data['ticket']);
            abort_if($actor === null, 403);
            $authorization = $server->validateAuthorizationRequest($psr->withQueryParams($transaction->request_parameters));
            $authorization->setUser(new PassportUser($actor->id));
            $decision = $transaction->decision;
            $approved = $decision['decision'] === 'approve';
            $authorization->setAuthorizationApproved($approved);
            $transaction->forceFill(['completed_at' => now()])->save();

            if (! $approved) {
                try {
                    $server->completeAuthorizationRequest($authorization, $response);
                    abort(500);
                } catch (OAuthServerException $error) {
                    return $error->generateHttpResponse($response);
                }
            }

            $client = $authorization->getClient();
            $connection = $consent->approve(
                $actor, $decision['organization_id'], $transaction->id,
                $client->getIdentifier(), $transaction->client_name, $decision['permissions'],
            );

            return $lifecycle->completeConsent($connection, fn () => $server->completeAuthorizationRequest($authorization, $response));
        });

        return $this->completionResponse($result, $data['transaction']);
    }

    private function completionResponse(ResponseInterface $result, string $transactionId): Response
    {
        $response = $this->convertResponse($result);
        $response->headers->setCookie($this->browserCookie($transactionId, '', 1));
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    private function frontendOrigin(): string
    {
        $origin = rtrim((string) config('app.frontend_url'), '/');
        abort_if($origin === '', 503);

        return $origin;
    }

    private function cookieName(string $transactionId): string
    {
        return 'kule_mcp_oauth_'.$transactionId;
    }

    private function browserCookie(string $transactionId, string $value, int $expires): Cookie
    {
        return Cookie::create($this->cookieName($transactionId), $value, $expires, '/oauth/mcp/complete')
            ->withSecure(str_starts_with(config('kule-mcp.origin'), 'https://'))
            ->withSameSite(Cookie::SAMESITE_LAX);
    }
}
