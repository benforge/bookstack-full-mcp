<?php

declare(strict_types=1);

namespace BookStackFullMcp\OAuth;

use DateTimeImmutable;
use Illuminate\Support\Carbon;
use stdClass;

/**
 * Reads a row of the code and token tables. A database driver can give a
 * flag or a number as an integer, a string or a boolean, so each reader
 * accepts these forms.
 */
final class GrantRow
{
    /**
     * @return StoredGrant|null null when the row is missing, revoked or expired
     */
    public static function usable(mixed $row): ?StoredGrant
    {
        if (! $row instanceof stdClass || self::revoked($row)) {
            return null;
        }

        $expiresAt = new DateTimeImmutable(self::text($row, 'expires_at'));

        if ($expiresAt <= Carbon::now()) {
            return null;
        }

        $scopes = json_decode(self::text($row, 'scopes'), true);
        return new StoredGrant(
            self::userId($row),
            self::text($row, 'client_id'),
            is_array($scopes) ? array_values(array_filter($scopes, is_string(...))) : [],
            self::text($row, 'resource'),
        );
    }

    public static function revoked(stdClass $row): bool
    {
        return ! in_array($row->revoked ?? null, [0, '0', false], true);
    }

    public static function userId(stdClass $row): int
    {
        $id = $row->user_id;

        return is_int($id) || is_string($id) ? (int) $id : 0;
    }

    public static function text(stdClass $row, string $column): string
    {
        $value = $row->{$column} ?? null;

        return is_string($value) ? $value : '';
    }
}
