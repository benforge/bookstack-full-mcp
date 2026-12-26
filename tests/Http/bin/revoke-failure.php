<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/host.php';

bootBookStackFixture(httpFixtureArgument(1));

$prefix = DB::connection()->getTablePrefix();
$trigger = $prefix . 'refuse_access_token_update';
$table = $prefix . 'full_mcp_access_tokens';

match (httpFixtureArgument(2)) {
    'create' => DB::unprepared("CREATE TRIGGER `$trigger` BEFORE UPDATE ON `$table` FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Test access token update failure'"),
    'drop' => DB::unprepared("DROP TRIGGER `$trigger`"),
    default => throw new InvalidArgumentException('Use create or drop.'),
};
