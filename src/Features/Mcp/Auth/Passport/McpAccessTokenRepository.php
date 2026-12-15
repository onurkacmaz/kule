<?php

namespace Features\Mcp\Auth\Passport;

use Laravel\Passport\Bridge\AccessTokenRepository;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;

final class McpAccessTokenRepository extends AccessTokenRepository
{
    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $lifecycle = app(McpPassportLifecycle::class);
        if (! $lifecycle->shouldBind($accessTokenEntity->getScopes())) {
            parent::persistNewAccessToken($accessTokenEntity);

            return;
        }

        $lifecycle->verifyAccess(
            $accessTokenEntity->getUserIdentifier(),
            $accessTokenEntity->getClient()->getIdentifier(),
            $accessTokenEntity->getScopes(),
        );
        parent::persistNewAccessToken($accessTokenEntity);

        $lifecycle->bindAccess($accessTokenEntity->getIdentifier());
    }
}
