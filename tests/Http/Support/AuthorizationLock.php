<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use PDO;
use RuntimeException;

final class AuthorizationLock
{
    public static function wait(string $id): void
    {
        $database = Fixtures::get()->database();
        $table = $database['prefix'] . 'full_mcp_authorizations';
        $deadline = microtime(true) + 10;

        do {
            // MySQL shows connections of the same account without the PROCESS privilege.
            $processes = Database::pdo()->query('SHOW FULL PROCESSLIST');
            foreach ($processes === false ? [] : $processes->fetchAll(PDO::FETCH_ASSOC) as $process) {
                if (self::isAuthorizationLockQuery($process, $database['name'], $table, $id)) {
                    return;
                }
            }

            usleep(20_000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException('The revocation command did not wait for the second authorization lock.');
    }

    private static function isAuthorizationLockQuery(mixed $process, string $schema, string $table, string $id): bool
    {
        if (!is_array($process) || $process['db'] !== $schema) {
            return false;
        }

        $sql = $process['Info'];
        $seconds = $process['Time'];

        return is_int($seconds) && $seconds >= 1 && is_string($sql) && self::locksAuthorization($sql, $table, $id);
    }

    private static function locksAuthorization(string $sql, string $table, string $id): bool
    {
        return str_contains($sql, "`$table`") && str_contains($sql, $id) && str_ends_with($sql, 'for update');
    }
}
