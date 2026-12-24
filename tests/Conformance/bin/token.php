<?php

declare(strict_types=1);

/**
 * Gets an access token with the read scope for the test account "writer",
 * through the authorization code flow with PKCE of the module, and writes it
 * to a new private file. The token is never printed.
 *
 * Usage: php tests/Conformance/bin/token.php <file>
 * It needs HTTP_TEST_FIXTURES of the ready instance.
 */

use BookStackFullMcp\Tests\Http\Support\OAuth;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$file = $argv[1] ?? '';

if ($file === '' || file_exists($file)) {
    fwrite(STDERR, "Usage: token.php <new file>\n");
    exit(2);
}

$token = OAuth::token('writer', OAuth::READ)->accessToken;
$mask = umask(0o077);
$written = file_put_contents($file, $token);
umask($mask);

if ($written === false) {
    fwrite(STDERR, "Cannot write the token file.\n");
    exit(1);
}

echo "Access token of the test account written to a private file.\n";
