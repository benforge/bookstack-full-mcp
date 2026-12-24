<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth\League;

use BookStackFullMcp\OAuth\ClientMetadata;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;

/**
 * A public client: no secret, PKCE required.
 */
final class ClientEntity implements ClientEntityInterface
{
    use ClientTrait;
    use EntityTrait;

    public function __construct(ClientMetadata $metadata)
    {
        $this->setIdentifier($metadata->clientId);
        $this->name = $metadata->name;
        $this->redirectUri = $metadata->redirectUris;
        $this->isConfidential = false;
    }
}
