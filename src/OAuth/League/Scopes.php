<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth\League;

use League\OAuth2\Server\Entities\ScopeEntityInterface;

/**
 * Converts League scope entities to scope names.
 */
final class Scopes
{
    /**
     * @param ScopeEntityInterface[] $scopes
     *
     * @return list<string>
     */
    public static function names(array $scopes): array
    {
        return array_values(array_map(static fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(), $scopes));
    }
}
