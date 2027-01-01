<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * A public OAuth client: from its metadata document or from the module
 * settings. A client is native only when the settings list its exact
 * client_id in native_client_ids.
 */
final readonly class ClientMetadata
{
    /**
     * @param non-empty-string $clientId
     * @param list<string> $redirectUris
     */
    public function __construct(
        public string $clientId,
        public string $name,
        public array $redirectUris,
        public bool $native,
    ) {
    }
}
