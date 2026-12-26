<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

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
     * Sets a BookStack setting of the instance, or removes it with null.
     * BookStack reads its settings again at each request.
     */
    public static function setting(string $key, ?string $value): void
    {
        $table = '`' . Fixtures::get()->database()['prefix'] . 'settings`';

        if ($value === null) {
            self::pdo()->prepare('DELETE FROM ' . $table . ' WHERE setting_key = ?')->execute([$key]);

            return;
        }

        self::pdo()->prepare('REPLACE INTO ' . $table . ' (setting_key, value, created_at, updated_at) VALUES (?, ?, NOW(), NOW())')
            ->execute([$key, $value]);
    }

    /**
     * Every value of every row of the table, as one string.
     */
    public static function dump(string $table): string
    {
        return (string) json_encode(self::rows($table));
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
