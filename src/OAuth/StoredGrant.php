<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

/**
 * What the module stores with a code or a token: the account, the client,
 * the granted scopes and the MCP resource.
 */
final readonly class StoredGrant
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public int $userId,
        public string $clientId,
        public array $scopes,
        public string $resource,
    ) {}

    public function allows(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}
