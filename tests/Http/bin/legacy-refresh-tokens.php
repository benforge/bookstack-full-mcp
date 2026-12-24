<?php

declare(strict_types=1);

/*
 * Makes refresh tokens of the test instance look like the rows of an earlier
 * version of the module: no authorization. Their authorizations are deleted.
 * The other rows stay as they are.
 *
 * Usage: php legacy-refresh-tokens.php <instance> <refresh-token>...
 */

use Illuminate\Support\Facades\DB;

[, $instance] = $argv;
$fingerprints = array_map(static fn (string $token): string => hash('sha256', $token), array_slice($argv, 2));

require $instance . '/vendor/autoload.php';
$app = require $instance . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$authorizations = DB::table('full_mcp_refresh_tokens')->whereIn('fingerprint', $fingerprints)->pluck('authorization_id')->filter()->unique()->all();
$changed = DB::table('full_mcp_refresh_tokens')->whereIn('fingerprint', $fingerprints)->update(['authorization_id' => null]);
DB::table('full_mcp_authorizations')->whereIn('id', $authorizations)->delete();

if ($changed !== count($fingerprints)) {
    fwrite(STDERR, sprintf("Expected %d refresh tokens, changed %d.\n", count($fingerprints), $changed));
    exit(1);
}

echo sprintf('%d refresh tokens without an authorization.', $changed), PHP_EOL;
