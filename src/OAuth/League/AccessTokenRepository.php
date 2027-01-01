<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth\League;

use BookStackFullMcp\OAuth\GrantStore;
use BookStackFullMcp\OAuth\ResourceContext;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use LogicException;

/**
 * Stores the fingerprint of each new access token with the resource of its grant.
 */
final readonly class AccessTokenRepository implements AccessTokenRepositoryInterface
{
    public function __construct(
        private GrantStore $store,
        private ResourceContext $context,
    ) {
    }

    public function getNewToken(ClientEntityInterface $clientEntity, array $scopes, ?string $userIdentifier = null): AccessTokenEntityInterface
    {
        return new AccessTokenEntity($clientEntity, $scopes, $userIdentifier);
    }

    public function persistNewAccessToken(AccessTokenEntityInterface $accessTokenEntity): void
    {
        $this->store->storeAccessToken(
            $accessTokenEntity->getIdentifier(),
            (int) $accessTokenEntity->getUserIdentifier(),
            $accessTokenEntity->getClient()->getIdentifier(),
            Scopes::names($accessTokenEntity->getScopes()),
            $this->context->require(),
            $accessTokenEntity->getExpiryDateTime(),
        );
    }

    /**
     * Only the refresh grant of League revokes the old access token, and
     * RefreshTokenGrant replaces that step with GrantStore. A call is a
     * programming error.
     */
    public function revokeAccessToken(string $tokenId): void
    {
        throw new LogicException('The refresh grant of the module revokes the access token through the grant store.');
    }

    /**
     * Only the resource server of League reads this, and the module checks
     * its access tokens in McpAuthenticate. A call is a programming error.
     */
    public function isAccessTokenRevoked(string $tokenId): bool
    {
        throw new LogicException('The module checks its access tokens through the grant store.');
    }
}
