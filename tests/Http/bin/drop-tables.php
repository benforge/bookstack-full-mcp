<?php

declare(strict_types=1);

/*
 * Drops the tables of the test schema that start with the table prefix of
 * the test instance. Other tables of the schema stay as they are.
 *
 * With --list-module-tables, prints the module tables as JSON and drops nothing.
 *
 * Usage: php drop-tables.php <table-prefix> [--list-module-tables]
 * Environment: DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME, DB_PASSWORD.
 */

$prefix = $argv[1] ?? '';
$listOnly = ($argv[2] ?? '') === '--list-module-tables';

if (preg_match('/^[a-z][a-z0-9_]*_$/', $prefix) !== 1) {
    fwrite(STDERR, "The table prefix must use lower-case letters, digits and underscores, and end with an underscore.\n");
    exit(2);
}

$pdo = new PDO(
    sprintf('mysql:host=%s;port=%d;dbname=%s', getenv('DB_HOST'), (int) getenv('DB_PORT'), getenv('DB_DATABASE')),
    (string) getenv('DB_USERNAME'),
    (string) getenv('DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
);

$pattern = str_replace('_', '\_', $prefix) . ($listOnly ? 'full\_mcp\_%' : '%');
$statement = $pdo->prepare('SELECT table_name FROM information_schema.tables WHERE table_schema = ? AND table_name LIKE ?');
$statement->execute([getenv('DB_DATABASE'), $pattern]);
$tables = $statement->fetchAll(PDO::FETCH_COLUMN);

if ($listOnly) {
    echo json_encode($tables, JSON_THROW_ON_ERROR), PHP_EOL;
    exit(0);
}

$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

foreach ($tables as $table) {
    if (! is_string($table) || ! str_starts_with($table, $prefix)) {
        throw new RuntimeException('The schema lists a table outside the test prefix.');
    }

    $pdo->exec('DROP TABLE `' . str_replace('`', '', $table) . '`');
}

$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

echo sprintf('Dropped %d tables with the prefix %s.', count($tables), $prefix), PHP_EOL;
