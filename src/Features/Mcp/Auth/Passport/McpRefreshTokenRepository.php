<?php

namespace Features\Mcp\Auth\Passport;

use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\Passport;

final class McpRefreshTokenRepository extends RefreshTokenRepository
{
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        if (! app(McpPassportLifecycle::class)->lockRefreshBinding($tokenId)) {
            return parent::isRefreshTokenRevoked($tokenId);
        }

        return Passport::refreshToken()->newQuery()->whereKey($tokenId)
            ->where('revoked', false)->lockForUpdate()->first() === null;
    }
}
