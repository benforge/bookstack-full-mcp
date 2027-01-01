<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use stdClass;

final class AuthorizationRevocation
{
    public static function forToken(string $token, ?string $clientId, bool $refreshFirst): void
    {
        $fingerprint = Fingerprint::of($token);
        $tables = $refreshFirst ? [Schema::REFRESH_TOKENS, Schema::ACCESS_TOKENS] : [Schema::ACCESS_TOKENS, Schema::REFRESH_TOKENS];

        DB::transaction(static function () use ($fingerprint, $clientId, $tables): void {
            foreach ($tables as $table) {
                $row = DB::table($table)->where('fingerprint', $fingerprint)->first();
                if ($row instanceof stdClass && ($clientId === null || $row->client_id === $clientId)) {
                    self::revokeTokenGrant($row, $table, $fingerprint);

                    return;
                }
            }
        });
    }

    public static function forAccount(int $userId, ?string $clientId): AccountRevocationCounts
    {
        return DB::transaction(static function () use ($userId, $clientId): AccountRevocationCounts {
            // Exchange locks the code first. Read the authorizations after
            // this wait so the list includes a just-completed exchange.
            $codeCount = self::revokeUnusedCodes($userId, $clientId);

            // Compare client IDs exactly. The database collation can ignore case.
            $authorizations = DB::table(Schema::AUTHORIZATIONS)
                ->where('user_id', $userId)->where('revoked', false)->orderBy('id')->get(['id', 'client_id']);
            // Lock all authorizations before taking any token locks.
            $locked = [];
            foreach ($authorizations as $row) {
                if (is_string($row->id) && ($clientId === null || $row->client_id === $clientId) && self::lock($row->id) !== null) {
                    $locked[] = $row->id;
                }
            }

            $count = 0;
            foreach ($locked as $id) {
                $count += self::revokeLocked($id);
            }

            return new AccountRevocationCounts($count, $codeCount);
        });
    }

    /**
     * Deletes the codes, the authorizations and the tokens of a deleted
     * account. The deletes lock the rows in the order of forAccount(): a
     * running exchange or rotation ends first, and the next deletes see its
     * rows.
     */
    public static function deleteAccount(int $userId): void
    {
        DB::transaction(static function () use ($userId): void {
            foreach ([Schema::AUTH_CODES, Schema::AUTHORIZATIONS, Schema::REFRESH_TOKENS, Schema::ACCESS_TOKENS] as $table) {
                DB::table($table)->where('user_id', $userId)->delete();
            }
        });
    }

    public static function lock(string $id): ?stdClass
    {
        return DB::table(Schema::AUTHORIZATIONS)->where('id', $id)->lockForUpdate()->first();
    }

    /**
     * Call inside a transaction with the authorization row locked. Read current
     * token rows so that a pair issued while waiting for the lock is also revoked.
     */
    public static function revokeLocked(string $id): int
    {
        $count = DB::table(Schema::AUTHORIZATIONS)->where('id', $id)->where('revoked', false)->update(['revoked' => true]);
        $refreshTokens = DB::table(Schema::REFRESH_TOKENS)->where('authorization_id', $id);
        $accessTokens = (clone $refreshTokens)->lockForUpdate()->pluck('access_token_fingerprint');
        $refreshTokens->update(['revoked' => true]);
        DB::table(Schema::ACCESS_TOKENS)->whereIn('fingerprint', $accessTokens)->update(['revoked' => true]);

        return $count;
    }

    private static function revokeUnusedCodes(int $userId, ?string $clientId): int
    {
        $ids = DB::table(Schema::AUTH_CODES)
            ->where('user_id', $userId)
            ->where('revoked', false)
            ->where('expires_at', '>', new DateTimeImmutable())
            ->lockForUpdate()
            ->get(['id', 'client_id'])
            ->filter(static fn (stdClass $row): bool => $clientId === null || $row->client_id === $clientId)
            ->pluck('id');

        return DB::table(Schema::AUTH_CODES)->whereIn('id', $ids)->update(['revoked' => true]);
    }

    private static function revokeTokenGrant(stdClass $row, string $table, string $fingerprint): void
    {
        // Token-to-authorization links do not change during rotation.
        $id = $table === Schema::REFRESH_TOKENS
            ? $row->authorization_id
            : DB::table(Schema::REFRESH_TOKENS)->where('access_token_fingerprint', $fingerprint)->value('authorization_id');

        if (is_string($id) && self::lock($id) !== null) {
            self::revokeLocked($id);

            return;
        }

        // Earlier versions stored tokens without an authorization.
        DB::table($table)->where('fingerprint', $fingerprint)->update(['revoked' => true]);
        if ($table === Schema::REFRESH_TOKENS && is_string($row->access_token_fingerprint)) {
            DB::table(Schema::ACCESS_TOKENS)->where('fingerprint', $row->access_token_fingerprint)->update(['revoked' => true]);
        }
    }
}
