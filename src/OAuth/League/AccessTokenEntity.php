<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth\League;

use League\OAuth2\Server\CryptKeyInterface;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\Traits\TokenEntityTrait;

/**
 * An opaque access token. League gives it a random identifier of 40 bytes,
 * as 80 hexadecimal characters. That identifier is the token: no JWT, no
 * signing key. The database keeps only its fingerprint.
 */
final class AccessTokenEntity implements AccessTokenEntityInterface
{
    use EntityTrait;
    use TokenEntityTrait;

    /**
     * @param ScopeEntityInterface[] $scopes
     */
    public function __construct(ClientEntityInterface $client, array $scopes, ?string $userIdentifier)
    {
        $this->setClient($client);

        foreach ($scopes as $scope) {
            $this->addScope($scope);
        }

        if ($userIdentifier !== null && $userIdentifier !== '') {
            $this->setUserIdentifier($userIdentifier);
        }
    }

    public function setPrivateKey(CryptKeyInterface $privateKey): void
    {
        // Opaque tokens are not signed.
    }

    public function toString(): string
    {
        return $this->getIdentifier();
    }
}
