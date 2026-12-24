<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * A public OAuth client: from its metadata document or from the module settings.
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
    ) {}
}
