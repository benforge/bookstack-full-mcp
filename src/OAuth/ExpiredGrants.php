<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Deletes the OAuth data that can no longer be used.
 *
 * A code or a token whose expiry date has passed is refused, also when it is
 * used or revoked, so its row is deleted. A used refresh token that has not
 * expired stays: when it comes back, it still revokes its authorization. An
 * authorization without a refresh token can issue no token, so its row is
 * deleted after the tokens.
 *
 * Each step reads the keys of a batch of rows without a lock, then deletes
 * these rows by their key, so the purge locks only the rows that it deletes.
 */
final class ExpiredGrants
{
    /**
     * @return array<string, int> table => number of rows deleted
     */
    public static function purge(): array
    {
        $now = new DateTimeImmutable();
        $expired = static fn (Builder $query): Builder => $query->where('expires_at', '<=', $now);

        return [
            Schema::AUTH_CODES => self::delete(Schema::AUTH_CODES, 'id', $expired),
            Schema::ACCESS_TOKENS => self::delete(Schema::ACCESS_TOKENS, 'fingerprint', $expired),
            Schema::REFRESH_TOKENS => self::delete(Schema::REFRESH_TOKENS, 'fingerprint', $expired),
            Schema::AUTHORIZATIONS => self::delete(Schema::AUTHORIZATIONS, 'id', self::withoutRefreshToken(...)),
        ];
    }

    private static function batchSize(): int
    {
        return 1000;
    }

    private static function withoutRefreshToken(Builder $query): Builder
    {
        return $query->whereNotExists(static fn (Builder $tokens): Builder => $tokens
            ->from(Schema::REFRESH_TOKENS)
            ->whereColumn(Schema::REFRESH_TOKENS . '.authorization_id', Schema::AUTHORIZATIONS . '.id'));
    }

    /**
     * @param Closure(Builder): Builder $scope the rows to delete
     */
    private static function delete(string $table, string $key, Closure $scope): int
    {
        $count = 0;
        $scope(DB::table($table)->select($key))->chunkById(self::batchSize(), static function (Collection $rows) use ($table, $key, $scope, &$count): void {
            $count += $scope(DB::table($table))->whereIn($key, $rows->pluck($key)->all())->delete();
        }, $key);

        return $count;
    }
}
