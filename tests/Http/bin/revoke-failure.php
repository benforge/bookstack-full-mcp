<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/host.php';

bootBookStackFixture(httpFixtureArgument(1));

$connection = DB::connection();
$prefix = $connection->getTablePrefix();
if (preg_match('/\A[a-zA-Z0-9_]*\z/', $prefix) !== 1) {
    throw new InvalidArgumentException('Invalid fixture table prefix.');
}

$pdo = $connection->getPdo();
$trigger = $prefix . 'refuse_access_token_update';
$table = $prefix . 'full_mcp_access_tokens';

match (httpFixtureArgument(2)) {
    'create' => $pdo->exec("CREATE TRIGGER `$trigger` BEFORE UPDATE ON `$table` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Test access token update failure'"),
    'drop' => $pdo->exec("DROP TRIGGER `$trigger`"),
    default => throw new InvalidArgumentException('Use create or drop.'),
};
