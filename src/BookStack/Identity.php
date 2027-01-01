<?php

declare(strict_types=1);

namespace BookStackFullMcp\BookStack;

use BookStack\Users\Models\User;

/**
 * The BookStack account and the OAuth scopes of the current MCP request only.
 */
final readonly class Identity
{
    /**
     * @param list<string> $scopes
     */
    public function __construct(
        public User $user,
        public array $scopes,
    ) {
    }
}
