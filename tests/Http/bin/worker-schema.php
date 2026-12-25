<?php

declare(strict_types=1);

require_once __DIR__ . '/host.php';

$action = match (httpFixtureArgument(1)) {
    'create' => 'CREATE',
    'drop' => 'DROP',
    default => throw new InvalidArgumentException('Use create or drop.'),
};
$schema = httpFixtureArgument(2);
if (preg_match('/^bsfm_[0-9a-f]{24}$/D', $schema) !== 1) {
    throw new InvalidArgumentException('A generated worker database name is required.');
}

$host = getenv('DB_HOST');
$port = getenv('DB_PORT');
$dsn = sprintf(
    'mysql:host=%s;port=%d',
    is_string($host) && $host !== '' ? $host : '127.0.0.1',
    is_string($port) && $port !== '' ? (int) $port : 3306,
);
$connection = new PDO($dsn, (string) getenv('DB_USERNAME'), (string) getenv('DB_PASSWORD'));
$connection->exec("{$action} DATABASE `{$schema}`");
