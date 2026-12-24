<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth\League;

use BookStackFullMcp\OAuth\ClientResolver;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;

/**
 * Public clients only: preregistered in the settings, or identified by CIMD.
 */
final readonly class ClientRepository implements ClientRepositoryInterface
{
    public function __construct(private ClientResolver $resolver) {}

    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        $metadata = $this->resolver->resolve($clientIdentifier);

        return $metadata === null ? null : new ClientEntity($metadata);
    }

    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        return $clientSecret === null
            && in_array($grantType, ['authorization_code', 'refresh_token'], true)
            && $this->resolver->resolve($clientIdentifier) !== null;
    }
}
