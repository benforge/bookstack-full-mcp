<?php

declare(strict_types=1);

/*
 * Changes the stored state of a grant in the test instance, as time or another
 * resource would. "unrevoke" makes a revoked token usable again, as a defect
 * would, to show that a check sees it. The tokens are looked up by their
 * SHA-256 fingerprint.
 *
 * Usage:
 *   php grant-state.php <instance> expire <access|refresh> <token>
 *   php grant-state.php <instance> expire-codes <user-id>
 *   php grant-state.php <instance> rebind <access-token> <resource>
 *   php grant-state.php <instance> unrevoke <access|refresh> <token>
 */

[, $instance, $action] = $argv;

require $instance . '/vendor/autoload.php';
$app = require $instance . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$db = Illuminate\Support\Facades\DB::connection();
$past = now()->subHour();

$changed = match ($action) {
    'expire' => in_array($argv[3], ['access', 'refresh'], true)
        ? $db->table('full_mcp_' . $argv[3] . '_tokens')->where('fingerprint', hash('sha256', $argv[4]))->update(['expires_at' => $past])
        : 0,
    'expire-codes' => $db->table('full_mcp_auth_codes')->where('user_id', (int) $argv[3])->where('revoked', false)->update(['expires_at' => $past]),
    'unrevoke' => in_array($argv[3], ['access', 'refresh'], true)
        ? $db->table('full_mcp_' . $argv[3] . '_tokens')->where('fingerprint', hash('sha256', $argv[4]))->update(['revoked' => false])
        : 0,
    'rebind' => $db->table('full_mcp_access_tokens')->where('fingerprint', hash('sha256', $argv[3]))->update(['resource' => $argv[4]]),
    default => 0,
};

if ($changed === 0) {
    fwrite(STDERR, "No grant changed for: $action\n");
    exit(1);
}

echo "Changed $changed grant(s).", PHP_EOL;
