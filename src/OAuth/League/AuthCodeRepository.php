<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth\League;

use BookStackFullMcp\OAuth\GrantStore;
use BookStackFullMcp\OAuth\ResourceContext;
use League\OAuth2\Server\Entities\AuthCodeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;

/**
 * Codes are used once. League checks the code at the start of the exchange
 * and revokes it at the end. The check locks the row, and the token endpoint
 * runs in a transaction, so a concurrent exchange of the same code waits and
 * then sees the code as used.
 */
final readonly class AuthCodeRepository implements AuthCodeRepositoryInterface
{
    public function __construct(
        private GrantStore $store,
        private ResourceContext $context,
    ) {}

    public function getNewAuthCode(): AuthCodeEntityInterface
    {
        return new AuthCodeEntity();
    }

    public function persistNewAuthCode(AuthCodeEntityInterface $authCodeEntity): void
    {
        $this->store->storeCode(
            $authCodeEntity->getIdentifier(),
            (int) $authCodeEntity->getUserIdentifier(),
            $authCodeEntity->getClient()->getIdentifier(),
            Scopes::names($authCodeEntity->getScopes()),
            $this->context->require(),
            $authCodeEntity->getExpiryDateTime(),
        );
    }

    public function revokeAuthCode(string $codeId): void
    {
        $this->store->markCodeUsed($codeId);
    }

    /**
     * The code must be unused and unexpired, and the token request must name
     * the resource of the code.
     */
    public function isAuthCodeRevoked(string $codeId): bool
    {
        $grant = $this->store->lockUsableCode($codeId);

        if ($grant === null) {
            return true;
        }

        // Reject a CIMD client mismatch as an invalid grant before League
        // reports it as a malformed request.
        if ($this->context->cimdTokenClientId !== null && $this->context->cimdTokenClientId !== $grant->clientId) {
            throw OAuthServerException::invalidGrant('The authorization code belongs to another client.');
        }

        $this->context->bindTo($grant->resource);

        return false;
    }
}
