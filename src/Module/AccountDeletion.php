<?php

declare(strict_types=1);

namespace BookStackFullMcp\Module;

use BookStack\Activity\ActivityType;
use BookStack\Users\Models\User;
use BookStackFullMcp\OAuth\AuthorizationRevocation;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Deletes the OAuth grants of an account that BookStack deletes.
 *
 * BookStack deletes only its native API tokens. It logs the "user_delete"
 * activity after it deleted the account, outside a transaction, so a failure
 * here does not stop the deletion. The log entry gives the account ID and the
 * class of the exception only: the message of a database error can contain
 * the values of the query.
 */
final class AccountDeletion
{
    /**
     * Listener of the ACTIVITY_LOGGED theme event. It returns nothing, so the
     * next listeners of the event run.
     */
    public static function handle(string $type, mixed $detail): void
    {
        if ($type !== ActivityType::USER_DELETE || !$detail instanceof User) {
            return;
        }

        try {
            AuthorizationRevocation::deleteAccount($detail->id);
        } catch (Throwable $exception) {
            Log::error('OAuth grants of a deleted BookStack account were not deleted.', [
                'user_id' => $detail->id,
                'exception' => $exception::class,
            ]);
        }
    }
}
