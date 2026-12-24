<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth\League;

use BookStackFullMcp\OAuth\ClientMetadata;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\Traits\ClientTrait;
use League\OAuth2\Server\Entities\Traits\EntityTrait;

/**
 * A public client: no secret, PKCE required. A native client may use a plain
 * HTTP loopback redirect URI.
 */
final class ClientEntity implements ClientEntityInterface
{
    use ClientTrait;
    use EntityTrait;

    public readonly bool $native;

    public function __construct(ClientMetadata $metadata)
    {
        $this->native = $metadata->native;
        $this->setIdentifier($metadata->clientId);
        $this->name = $metadata->name;
        $this->redirectUri = $metadata->redirectUris;
        $this->isConfidential = false;
    }
}
