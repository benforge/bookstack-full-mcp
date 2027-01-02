<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;

/*
 * Runs tests/Http/DemoDataTest.php in its own Pest process, then reads the
 * schema after the end of that suite. The tables that the schema had before,
 * outside the prefix of the demonstration data, must stay as they were: for
 * example the tables of the demonstration bench, whose prefix is bsfm_demo_.
 *
 * The Pest process runs without DB_DATABASE, as each Pest worker of a
 * parallel run: the BookStack commands read the schema in the .env file of
 * the instance.
 */

/** @return list<string> The tables of the schema that the test adds when the schema does not have them. */
function demoRunTables(): array
{
    return ['bsfm_demo_control', 'bsfm_demo_witness'];
}

/** @return array<string, list<array<array-key, mixed>>|null> The rows of each table, null for a table that the schema does not have. */
function demoRunRows(): array
{
    $rows = [];
    $statement = Database::pdo()->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = ? AND table_name = ?');
    foreach (demoRunTables() as $table) {
        $statement->execute([Fixtures::get()->database()['name'], $table]);
        $rows[$table] = $statement->fetchColumn() === 0 ? null : demoRunTableRows($table);
    }

    return $rows;
}

/** @return list<array<array-key, mixed>> */
function demoRunTableRows(string $table): array
{
    $rows = Database::pdo()->query('SELECT * FROM `' . $table . '` ORDER BY 1');

    return $rows === false ? [] : array_values(array_filter($rows->fetchAll(PDO::FETCH_ASSOC), is_array(...)));
}

/** @return list<string> The tables that the test created: each table that the schema did not have. */
function demoRunCreate(): array
{
    $created = [];
    foreach (demoRunRows() as $table => $rows) {
        if ($rows === null) {
            Database::pdo()->exec('CREATE TABLE `' . $table . '` (id INT)');
            $created[] = $table;
        }
    }

    if (in_array('bsfm_demo_witness', $created, true)) {
        Database::pdo()->exec('INSERT INTO `bsfm_demo_witness` (id) VALUES (1444)');
    }

    return $created;
}

it('keeps the other tables of the schema after the demonstration data suite ends', function (): void {
    $created = demoRunCreate();
    try {
        $before = demoRunRows();
        $result = (new PendingProcess(new Factory()))
            ->path(dirname(__DIR__, 2))
            ->env(['DB_DATABASE' => false, 'PARATEST' => false, 'UNIQUE_TEST_TOKEN' => false])
            ->timeout(600)
            ->run([PHP_BINARY, 'vendor/bin/pest', '-c', 'phpunit.http.xml', '--colors=never', 'tests/Http/DemoDataTest.php']);
        $output = $result->output() . $result->errorOutput();

        expect($output)->toMatch('/Tests:\s+\d+ passed/');
        expect($result->exitCode())->toBe(0);
        expect(demoRunRows())->toBe($before);
    } finally {
        foreach ($created as $table) {
            Database::pdo()->exec('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }
});
