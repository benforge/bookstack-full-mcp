<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth\League;

use BookStackFullMcp\OAuth\GrantStore;
use BookStackFullMcp\OAuth\ResourceContext;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use LogicException;

/**
 * Stores the fingerprint of each new refresh token with the resource and the
 * authorization of its grant. A rotation keeps the authorization of the old
 * token. A code exchange starts a new authorization. RefreshTokenGrant
 * consumes a token through GrantStore, in one step.
 */
final readonly class RefreshTokenRepository implements RefreshTokenRepositoryInterface
{
    public function __construct(
        private GrantStore $store,
        private ResourceContext $context,
    ) {
    }

    public function getNewRefreshToken(): RefreshTokenEntityInterface
    {
        return new RefreshTokenEntity();
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity): void
    {
        $accessToken = $refreshTokenEntity->getAccessToken();
        $userId = (int) $accessToken->getUserIdentifier();
        $clientId = $accessToken->getClient()->getIdentifier();

        $this->store->storeRefreshToken(
            $refreshTokenEntity->getIdentifier(),
            $accessToken->getIdentifier(),
            $this->context->authorization ?? GrantStore::newAuthorization($userId, $clientId),
            $userId,
            $clientId,
            Scopes::names($accessToken->getScopes()),
            $this->context->require(),
            $refreshTokenEntity->getExpiryDateTime(),
        );
    }

    /**
     * Only the refresh grant of League calls this, and RefreshTokenGrant
     * replaces it. A call is a programming error.
     */
    public function revokeRefreshToken(string $tokenId): void
    {
        throw new LogicException('The refresh grant of the module consumes the refresh token through the grant store.');
    }

    /**
     * Only the refresh grant of League calls this, and RefreshTokenGrant
     * replaces it. A call is a programming error.
     */
    public function isRefreshTokenRevoked(string $tokenId): bool
    {
        throw new LogicException('The refresh grant of the module consumes the refresh token through the grant store.');
    }
}
