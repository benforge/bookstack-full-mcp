<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth\League;

use BookStackFullMcp\OAuth\GrantStore;
use BookStackFullMcp\OAuth\ResourceContext;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;

/**
 * Stores the fingerprint of each new access token with the resource of its grant.
 */
final readonly class AccessTokenRepository implements AccessTokenRepositoryInterface
{
    public function __construct(
        private GrantStore $store,
        private ResourceContext $context,
    ) {}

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

    public function revokeAccessToken(string $tokenId): void
    {
        $this->store->revoke($tokenId, null, false);
    }

    public function isAccessTokenRevoked(string $tokenId): bool
    {
        return $this->store->usableAccessToken($tokenId) === null;
    }
}
