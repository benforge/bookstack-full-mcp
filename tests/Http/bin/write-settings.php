<?php

declare(strict_types=1);

/*
 * Writes the module settings of the HTTP checks: the origin of the test
 * metadata server and one preregistered client with a localhost redirect URI.
 *
 * Usage: php write-settings.php <instance-path> <cimd-origin>
 */

[, $instance, $cimdOrigin] = $argv;

$settings = [
    'client_metadata_origins' => [$cimdOrigin],
    'clients' => [
        [
            'client_id' => 'bsfm-http-preregistered',
            'client_name' => 'BookStack Full MCP preregistered test client',
            'redirect_uris' => ['http://localhost/callback'],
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
