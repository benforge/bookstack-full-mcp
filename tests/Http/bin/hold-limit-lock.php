<?php

declare(strict_types=1);

/*
 * Takes the lock of the OAuth request count of a client address in the cache
 * of the test instance, and keeps it: the lock expires after its 10 s, as the
 * lock of a stopped worker does.
 *
 * Usage: php hold-limit-lock.php <instance> <client-address>
 */

require_once __DIR__ . '/host.php';

$instance = httpFixtureArgument(1);
$address = httpFixtureArgument(2);

bootBookStackFixture($instance);

$name = 'bookstack-full-mcp:oauth-limit:' . hash('sha256', $address) . ':lock';

if (Illuminate\Support\Facades\Cache::lock($name, 10)->get() !== true) {
    fwrite(STDERR, "The lock of $address is not free.\n");
    exit(1);
}

echo "Holding the lock of $address.\n";
