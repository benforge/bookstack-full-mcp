<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

use Closure;
use PDO;
use RuntimeException;

/**
 * Reads the tables of the test instance. The password comes from DB_PASSWORD.
 * It can also hold a row lock, so that concurrent requests of the module wait
 * for it, and save the module tables to put them back later.
 */
final class Database
{
    private const string MODULE_TABLES = 'full_mcp_';

    /** The start of the copies of saveModuleTables(), after the table prefix. */
    private const string SAVED = 'saved_';

    private static ?PDO $pdo = null;

    /**
     * The module tables, without the table prefix of the instance.
     *
     * @return list<string>
     */
    public static function moduleTables(): array
    {
        return self::tablesStartingWith(self::MODULE_TABLES);
    }

    /**
     * The CREATE TABLE statement of the table.
     */
    public static function definition(string $table): string
    {
        $statement = self::pdo()->prepare('SHOW CREATE TABLE `' . Fixtures::get()->database()['prefix'] . $table . '`');
        $statement->execute();
        $row = $statement->fetch(PDO::FETCH_NUM);

        return is_array($row) && is_string($row[1] ?? null) ? $row[1] : '';
    }

    /**
     * Copies each module table with its rows. The copies replace the copies
     * of an earlier call.
     */
    public static function saveModuleTables(): void
    {
        self::drop(self::SAVED . self::MODULE_TABLES);
        foreach (self::moduleTables() as $table) {
            self::copy($table, self::SAVED . $table);
        }
    }

    public static function hasSavedModuleTables(): bool
    {
        return self::tablesStartingWith(self::SAVED . self::MODULE_TABLES) !== [];
    }

    /**
     * Replaces the module tables with the copies of saveModuleTables(). A
     * module table without a copy is dropped.
     */
    public static function restoreModuleTables(): void
    {
        self::dropModuleTables();
        foreach (self::tablesStartingWith(self::SAVED . self::MODULE_TABLES) as $saved) {
            self::copy($saved, substr($saved, strlen(self::SAVED)));
        }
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
     * Blocks the deletion of one access token row using only schema
     * privileges: a copy of the row in another table refers to it with a
     * foreign key.
     *
     * @template T
     * @param Closure(): T $action
     * @return T
     */
    public static function withBlockedAccessTokenDeletion(string $fingerprint, Closure $action): mixed
    {
        $prefix = Fixtures::get()->database()['prefix'];
        $table = $prefix . 'full_mcp_access_tokens';
        $blocker = $prefix . 'refuse_access_token_delete';
        $pdo = self::pdo();

        $pdo->exec("CREATE TABLE `$blocker` LIKE `$table`");
        try {
            $pdo->prepare("INSERT INTO `$blocker` SELECT * FROM `$table` WHERE fingerprint = ?")->execute([$fingerprint]);
            $pdo->exec("ALTER TABLE `$blocker` ADD CONSTRAINT `{$blocker}_fk` FOREIGN KEY (fingerprint) REFERENCES `$table` (fingerprint)");

            return $action();
        } finally {
            $pdo->exec("DROP TABLE `$blocker`");
        }
    }

    /**
     * Every value of every row of the table, as one string.
     */
    public static function dump(string $table): string
    {
        return (string) json_encode(self::rows($table));
    }

    /**
     * Drops the module tables. The copies of saveModuleTables() stay.
     */
    public static function dropModuleTables(): void
    {
        self::drop(self::MODULE_TABLES);
    }

    /**
     * The tables whose name starts with the table prefix of the instance and
     * the given start, without the table prefix.
     *
     * @return list<string>
     */
    private static function tablesStartingWith(string $start): array
    {
        $database = Fixtures::get()->database();
        $statement = self::pdo()->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema = ? AND table_name LIKE ? ORDER BY table_name');
        $statement->execute([$database['name'], str_replace('_', '\\_', $database['prefix'] . $start) . '%']);

        $tables = [];

        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $name) {
            if (is_string($name)) {
                $tables[] = substr($name, strlen($database['prefix']));
            }
        }

        return $tables;
    }

    private static function drop(string $start): void
    {
        $prefix = Fixtures::get()->database()['prefix'];
        foreach (self::tablesStartingWith($start) as $table) {
            self::pdo()->exec('DROP TABLE `' . $prefix . $table . '`');
        }
    }

    private static function copy(string $from, string $to): void
    {
        $prefix = Fixtures::get()->database()['prefix'];
        self::pdo()->exec(sprintf('CREATE TABLE `%2$s%1$s` LIKE `%2$s%3$s`', $to, $prefix, $from));
        self::pdo()->exec(sprintf('INSERT INTO `%2$s%1$s` SELECT * FROM `%2$s%3$s`', $to, $prefix, $from));
    }

    /** The shared connection also holds the fixture transaction. */
    public static function pdo(): PDO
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
