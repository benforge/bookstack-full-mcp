<?php

declare(strict_types=1);

/*
 * Changes the stored state of a grant in the test instance, as time or another
 * resource would. "unrevoke" makes a revoked token usable again, as a defect
 * would, to show that a check sees it. "drop-authorization" deletes the
 * authorization of a refresh token, as a manual cleanup of the table would.
 * The tokens are looked up by their SHA-256 fingerprint.
 *
 * Usage:
 *   php grant-state.php <instance> expire <access|refresh> <token>
 *   php grant-state.php <instance> expire-codes <user-id>
 *   php grant-state.php <instance> rebind <access-token> <resource>
 *   php grant-state.php <instance> unrevoke <access|refresh> <token>
 *   php grant-state.php <instance> drop-authorization <refresh-token>
 *   php grant-state.php <instance> missing-account <access-token> <refresh-token>
 */

require_once __DIR__ . '/host.php';

$instance = httpFixtureArgument(1);
$action = httpFixtureArgument(2);

bootBookStackFixture($instance);

$db = Illuminate\Support\Facades\DB::connection();
$past = now()->subHour();

$changed = match ($action) {
    'expire' => in_array(httpFixtureArgument(3), ['access', 'refresh'], true)
        ? $db->table('full_mcp_' . httpFixtureArgument(3) . '_tokens')->where('fingerprint', hash('sha256', httpFixtureArgument(4)))->update(['expires_at' => $past])
        : 0,
    'expire-codes' => $db->table('full_mcp_auth_codes')->where('user_id', (int) httpFixtureArgument(3))->where('revoked', false)->update(['expires_at' => $past]),
    'unrevoke' => in_array(httpFixtureArgument(3), ['access', 'refresh'], true)
        ? $db->table('full_mcp_' . httpFixtureArgument(3) . '_tokens')->where('fingerprint', hash('sha256', httpFixtureArgument(4)))->update(['revoked' => false])
        : 0,
    'drop-authorization' => $db->table('full_mcp_authorizations')
        ->where('id', $db->table('full_mcp_refresh_tokens')->where('fingerprint', hash('sha256', httpFixtureArgument(3)))->value('authorization_id'))
        ->delete(),
    'missing-account' => $db->table('full_mcp_access_tokens')->where('fingerprint', hash('sha256', httpFixtureArgument(3)))->update(['user_id' => 0])
        + $db->table('full_mcp_refresh_tokens')->where('fingerprint', hash('sha256', httpFixtureArgument(4)))->update(['user_id' => 0]),
    'rebind' => $db->table('full_mcp_access_tokens')->where('fingerprint', hash('sha256', httpFixtureArgument(3)))->update(['resource' => httpFixtureArgument(4)]),
    default => 0,
};

if ($changed === 0) {
    fwrite(STDERR, "No grant changed for: $action\n");
    exit(1);
}

echo "Changed $changed grant(s).", PHP_EOL;
