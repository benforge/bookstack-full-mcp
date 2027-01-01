<?php

declare(strict_types=1);

/*
 * Writes the module settings of the HTTP checks: the origins of the test
 * metadata servers, the native clients and two preregistered clients. The
 * first one is native, with a localhost redirect URI. The second one has an
 * HTTPS redirect URI, and its client_id differs from the first one only by
 * case.
 *
 * The native clients are the first preregistered client and the documents of
 * the metadata servers, except /web.json, /web-https.json, /self-native.json
 * and /Client.json.
 *
 * Usage: php write-settings.php <instance-path> <cimd-origin>...
 */

require_once __DIR__ . '/host.php';

$instance = httpFixtureArgument(1);

$cimdOrigins = array_slice(httpFixtureArguments(), 2);

$nativeDocuments = [
    'client.json', 'mismatch.json', 'confidential.json', 'plain-http.json', 'limit.json', 'over-limit.json',
    'oversized.json', 'redirect.json', 'slow-in-budget.json', 'slow-end.json', 'slow-headers.json', 'dripping-headers.json', 'cached.json', 'chunked.json', 'negotiated.json', 'gzip.json', 'deflate.json', 'empty-coding.json',
    'short-body.json', 'unterminated-chunked.json', 'undelimited.json',
];
$nativeClientIds = ['bsfm-http-preregistered'];

foreach ($cimdOrigins as $origin) {
    foreach ($nativeDocuments as $document) {
        $nativeClientIds[] = $origin . '/' . $document;
    }
}

$settings = [
    'client_metadata_origins' => $cimdOrigins,
    'native_client_ids' => $nativeClientIds,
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

if (! is_file($file)) {
    fwrite(STDERR, "Run the install command first: $file is missing.\n");
    exit(1);
}

file_put_contents($file, json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");
echo 'Test settings written.', PHP_EOL;
