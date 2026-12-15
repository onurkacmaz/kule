<?php

namespace Features\Mcp\Auth\Http;

use Features\Mcp\Auth\Passport\McpPassportLifecycle;
use Laravel\Passport\Http\Controllers\ConvertsPsrResponses;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

final class OAuthTokenController
{
    use ConvertsPsrResponses;

    public function __invoke(
        ServerRequestInterface $request,
        ResponseInterface $response,
        AuthorizationServer $server,
        McpPassportLifecycle $lifecycle,
    ): Response {
        try {
            $data = (array) $request->getParsedBody();
            $grant = $data['grant_type'] ?? null;
            if (array_key_exists('resource', $data) && $data['resource'] !== config('kule-mcp.origin').'/mcp') {
                throw OAuthServerException::invalidRequest('resource');
            }

            if (! in_array($grant, ['authorization_code', 'refresh_token'], true)) {
                throw OAuthServerException::unsupportedGrantType();
            }

            return $this->convertResponse($lifecycle->exchange(
                $request, fn () => $server->respondToAccessTokenRequest($request, $response)
            ));
        } catch (OAuthServerException $error) {
            return $this->convertResponse($error->generateHttpResponse($response));
        }
    }
}
