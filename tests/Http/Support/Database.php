<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use Closure;
use PDO;
use RuntimeException;

/**
 * Reads the tables of the test instance. The password comes from DB_PASSWORD.
 * It can also hold a row lock, so that concurrent requests of the module wait
 * for it.
 */
final class Database
{
    private static ?PDO $pdo = null;

    /**
     * The module tables, without the table prefix of the instance.
     *
     * @return list<string>
     */
    public static function moduleTables(): array
    {
        $database = Fixtures::get()->database();
        $statement = self::pdo()->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema = ? AND table_name LIKE ? ORDER BY table_name');
        $statement->execute([$database['name'], str_replace('_', '\_', $database['prefix']) . 'full\_mcp\_%']);

        $tables = [];

        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $name) {
            if (is_string($name)) {
                $tables[] = substr($name, strlen($database['prefix']));
            }
        }

        return $tables;
    }

    /**
     * @param array<string, int|string> $where
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(string $table, array $where = []): array
    {
        $sql = 'SELECT * FROM `' . Fixtures::get()->database()['prefix'] . $table . '`';
        $conditions = array_map(static fn (string $column): string => '`' . $column . '` = ?', array_keys($where));

        if ($conditions !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $statement = self::pdo()->prepare($sql);
        $statement->execute(array_values($where));

        /** @var list<array<string, mixed>> $rows */
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * Locks the rows until unlock(), as a request of the module does. A
     * request that locks the same rows waits until then.
     *
     * @param array<string, int|string> $where
     */
    public static function lock(string $table, array $where): void
    {
        $columns = array_map(static fn (string $column): string => '`' . $column . '` = ?', array_keys($where));
        $statement = self::pdo()->prepare('SELECT * FROM `' . Fixtures::get()->database()['prefix'] . $table . '` WHERE ' . implode(' AND ', $columns) . ' FOR UPDATE');

        self::pdo()->beginTransaction();
        $statement->execute(array_values($where));

        if ($statement->fetchAll() === []) {
            self::pdo()->rollBack();

            throw new RuntimeException(sprintf('No row of %s to lock.', $table));
        }
    }

    /** @param array<string, int|string> $row */
    public static function insert(string $table, array $row): void
    {
        $table = Fixtures::get()->database()['prefix'] . $table;
        $columns = implode('`, `', array_keys($row));
        $values = implode(', ', array_fill(0, count($row), '?'));
        self::pdo()->prepare("INSERT INTO `$table` (`$columns`) VALUES ($values)")->execute(array_values($row));
    }

    public static function waitForAuthorizationLock(string $id): void
    {
        $database = Fixtures::get()->database();
        $table = $database['prefix'] . 'full_mcp_authorizations';
        $deadline = microtime(true) + 10;

        do {
            // MySQL shows connections of the same account without the PROCESS privilege.
            $processes = self::pdo()->query('SHOW FULL PROCESSLIST');
            foreach ($processes === false ? [] : $processes->fetchAll(PDO::FETCH_ASSOC) as $process) {
                if (self::isAuthorizationLockQuery($process, $database['name'], $table, $id)) {
                    return;
                }
            }

            usleep(20_000);
        } while (microtime(true) < $deadline);

        throw new RuntimeException('The revocation command did not wait for the second authorization lock.');
    }

    /**
     * Releases the lock of lock(), if any. The next reads see the latest
     * committed rows.
     */
    public static function unlock(): void
    {
        if (self::pdo()->inTransaction()) {
            self::pdo()->commit();
        }
    }

    /**
     * Blocks revocation of one access token using only schema privileges.
     *
     * @template T
     * @param Closure(): T $action
     * @return T
     */
    public static function withBlockedAccessTokenRevocation(string $accessToken, Closure $action): mixed
    {
        $prefix = Fixtures::get()->database()['prefix'];
        $table = $prefix . 'full_mcp_access_tokens';
        $constraint = $prefix . 'refuse_access_token_update';
        $fingerprint = hash('sha256', $accessToken);
        $pdo = self::pdo();

        $pdo->exec("ALTER TABLE `$table` ADD CONSTRAINT `$constraint` CHECK (fingerprint <> '$fingerprint' OR revoked = 0)");
        try {
            return $action();
        } finally {
            $pdo->exec("ALTER TABLE `$table` DROP CONSTRAINT `$constraint`");
        }
    }

    /**
     * Every value of every row of the table, as one string.
     */
    public static function dump(string $table): string
    {
        return (string) json_encode(self::rows($table));
    }

    private static function isAuthorizationLockQuery(mixed $process, string $schema, string $table, string $id): bool
    {
        if (!is_array($process) || $process['db'] !== $schema) {
            return false;
        }

        $sql = $process['Info'];
        $seconds = $process['Time'];

        return is_int($seconds) && $seconds >= 1 && is_string($sql)
            && str_contains($sql, "`$table`") && str_contains($sql, $id) && str_ends_with($sql, 'for update');
    }

    private static function pdo(): PDO
    {
        if (self::$pdo instanceof PDO) {
            return self::$pdo;
        }

        $password = getenv('DB_PASSWORD');

        if (!is_string($password) || $password === '') {
            throw new RuntimeException('DB_PASSWORD is not set.');
        }

        $database = Fixtures::get()->database();

        return self::$pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $database['host'], $database['port'], $database['name']),
            $database['user'],
            $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
    }
}
