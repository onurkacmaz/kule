<?php

namespace Features\Mcp\Auth\Passport;

use Laravel\Passport\Bridge\AuthCodeRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;

final class McpAuthCodeRepository extends AuthCodeRepository
{
    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        // Passport retains repositories in singleton servers. Resolve the
        // lifecycle locally so each callback uses the active request scope.
        $lifecycle = app(McpPassportLifecycle::class);
        if (! $lifecycle->shouldBind($authCodeEntity->getScopes())) {
            parent::persistNewAuthCode($authCodeEntity);

            return;
        }

        $lifecycle->verifyConsent(
            $authCodeEntity->getUserIdentifier(),
            $authCodeEntity->getClient()->getIdentifier(),
            $authCodeEntity->getScopes(),
        );
        parent::persistNewAuthCode($authCodeEntity);

        $lifecycle->bindAuthCode($authCodeEntity->getIdentifier(), $authCodeEntity->getClient()->getIdentifier());
    }

    public function isAuthCodeRevoked(string $codeId): bool
    {
        if (! app(McpPassportLifecycle::class)->lockAuthCodeBinding($codeId)) {
            return parent::isAuthCodeRevoked($codeId);
        }

        // Read after locking the connection, including at repeatable-read isolation.
        return Passport::authCode()->newQuery()->whereKey($codeId)->where('revoked', false)->lockForUpdate()->first() === null;
    }
}
