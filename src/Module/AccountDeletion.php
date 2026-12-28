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
 * here does not stop the deletion. The BookStack log gets the account ID and
 * the class of the exception only: the message of a database error can
 * contain the values of the query. When this log cannot write, the failure
 * is not recorded.
 */
final class AccountDeletion
{
    private const string FAILURE = 'OAuth grants of a deleted BookStack account were not deleted.';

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
            self::logFailure($detail->id, $exception);
        }
    }

    /**
     * BookStack already deleted the account, so no exception leaves the
     * listener: it would change the response of BookStack into an error.
     * When the BookStack log cannot write, the failure is not recorded.
     */
    private static function logFailure(int $userId, Throwable $exception): void
    {
        try {
            Log::error(self::FAILURE, ['user_id' => $userId, 'exception' => $exception::class]);
        } catch (Throwable) {
            // The account is deleted all the same, without a record of the failure.
        }
    }
}
