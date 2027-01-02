<?php

declare(strict_types=1);

namespace BookStackFullMcp\Tests\Http\Support;

/**
 * Witness tables of tests/Http/DemoDataTest.php: tables of the schema outside
 * the prefix of the demonstration data, as the tables of the demonstration
 * bench or of another bench in the same schema.
 *
 * Their names are new for each run. The test creates each table once, and
 * drops only the tables that it created.
 */
final class DemoWitnesses
{
    private static ?string $run = null;

    /** @var list<string> */
    private static array $created = [];

    /** @return list<string> */
    public static function tables(): array
    {
        self::$run ??= bin2hex(random_bytes(6));

        return ['bsfm_dem2_' . self::$run . '_witness', 'bsfm_demo_' . self::$run . '_witness'];
    }

    /** Creates each table. A table that the schema already has stops the test: it is not a table of this run. */
    public static function create(): void
    {
        foreach (self::tables() as $table) {
            Database::pdo()->exec('CREATE TABLE `' . $table . '` (id INT)');
            self::$created[] = $table;
        }
    }

    public static function dropCreated(): void
    {
        foreach (self::$created as $table) {
            Database::pdo()->exec('DROP TABLE `' . $table . '`');
        }

        self::$created = [];
    }
}
