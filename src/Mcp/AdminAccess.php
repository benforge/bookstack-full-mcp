<?php

declare(strict_types=1);

namespace BookStackFullMcp\Mcp;

use BookStackFullMcp\OAuth\Scopes;

/** The prerequisite sentence of the audit log, account and role tools. */
final class AdminAccess
{
    /** @param non-empty-string ...$rights the BookStack permissions that the tool needs */
    public static function requires(string ...$rights): string
    {
        return 'Requires ' . Scopes::READ . ' and ' . Scopes::ADMIN
            . ', and the ' . implode(' and ', $rights)
            . (count($rights) === 1 ? ' permission' : ' permissions') . ' in BookStack.';
    }
}
