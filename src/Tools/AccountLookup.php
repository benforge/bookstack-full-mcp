<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tools;

/**
 * A read of BookStack accounts and roles that has no REST route. BookStack
 * gives it to the signed-in account in its web pages only.
 */
enum AccountLookup
{
    /** The ID and name of the signed-in account. */
    case OwnAccount;

    /** The roles and accounts that a content permission change can use. */
    case PermissionChoices;
}
