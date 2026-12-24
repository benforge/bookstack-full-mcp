<?php

declare(strict_types=1);

/*
 * Writes the module settings of the HTTP checks: the origins of the test
 * metadata servers and two preregistered clients. The first one has a
 * localhost redirect URI. The second one has an HTTPS redirect URI, and its
 * client_id differs from the first one only by case.
 *
 * Usage: php write-settings.php <instance-path> <cimd-origin>...
 */

[, $instance] = $argv;
$cimdOrigins = array_slice($argv, 2);

$settings = [
    'client_metadata_origins' => $cimdOrigins,
    'clients' => [
        [
            'client_id' => 'bsfm-http-preregistered',
            'client_name' => 'BookStack Full MCP preregistered test client',
            'redirect_uris' => ['http://localhost/callback'],
        ],
        [
            'client_id' => 'BSFM-HTTP-PREREGISTERED',
            'client_name' => 'BookStack Full MCP web test client',
            'redirect_uris' => ['https://client.example.test/callback'],
        ],
    ],
];

$file = $instance . '/storage/bookstack-full-mcp/settings.json';

if (!is_file($file)) {
    fwrite(STDERR, "Run the install command first: $file is missing.\n");
    exit(1);
}

file_put_contents($file, json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
echo 'Test settings written.', PHP_EOL;
