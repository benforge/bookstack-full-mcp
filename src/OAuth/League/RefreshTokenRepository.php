<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth\League;

use BookStackFullMcp\OAuth\GrantStore;
use BookStackFullMcp\OAuth\ResourceContext;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;

/**
 * Stores the fingerprint of each new refresh token with the resource of its
 * grant. RefreshTokenGrant consumes a token through GrantStore, in one step.
 */
final readonly class RefreshTokenRepository implements RefreshTokenRepositoryInterface
{
    public function __construct(
        private GrantStore $store,
        private ResourceContext $context,
    ) {}

    public function getNewRefreshToken(): RefreshTokenEntityInterface
    {
        return new RefreshTokenEntity();
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $accessToken = $refreshTokenEntity->getAccessToken();

        $this->store->storeRefreshToken(
            $refreshTokenEntity->getIdentifier(),
            $accessToken->getIdentifier(),
            (int) $accessToken->getUserIdentifier(),
            $accessToken->getClient()->getIdentifier(),
            Scopes::names($accessToken->getScopes()),
            $this->context->require(),
            $refreshTokenEntity->getExpiryDateTime(),
        );
    }

    public function revokeRefreshToken(string $tokenId): void
    {
        $this->store->revoke($tokenId, null, true);
    }

    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        return $this->store->usableRefreshToken($tokenId) === null;
    }
}
