<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth\League;

use BookStackFullMcp\OAuth\ClientResolver;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use LogicException;

/**
 * Public clients only: preregistered in the settings, or identified by CIMD.
 */
final readonly class ClientRepository implements ClientRepositoryInterface
{
    public function __construct(private ClientResolver $resolver)
    {
    }

    public function getClientEntity(string $clientIdentifier): ?ClientEntityInterface
    {
        $metadata = $this->resolver->resolve($clientIdentifier);

        return $metadata === null ? null : new ClientEntity($metadata);
    }

    /**
     * League checks a client secret only for a confidential client, and each
     * client of the module is public. A call is a programming error.
     */
    public function validateClient(string $clientIdentifier, ?string $clientSecret, ?string $grantType): bool
    {
        throw new LogicException('The module has public clients only, so no client secret is checked.');
    }
}
