<?php

declare(strict_types=1);

/*
 * Serves the Client ID Metadata Documents of the HTTP checks over HTTPS.
 *
 * /client.json          A valid public client.
 * /mismatch.json        A document whose client_id is not its own URL.
 * /confidential.json    A client that asks for a secret-based authentication method.
 *
 * The server answers one connection at a time, which is enough for the checks.
 *
 * Usage: php cimd-server.php <port> <certificate-file> <key-file>
 */

[, $port, $certificate, $key] = $argv;

$origin = 'https://127.0.0.1:' . $port;
$valid = [
    'client_id' => $origin . '/client.json',
    'client_name' => 'BookStack Full MCP test client',
    'redirect_uris' => ['http://127.0.0.1/callback', 'https://client.example.test/callback'],
    'grant_types' => ['authorization_code', 'refresh_token'],
    'response_types' => ['code'],
    'token_endpoint_auth_method' => 'none',
];

$documents = [
    '/client.json' => $valid,
    '/mismatch.json' => ['client_id' => $origin . '/client.json'] + $valid,
    '/confidential.json' => [
        'client_id' => $origin . '/confidential.json',
        'token_endpoint_auth_method' => 'client_secret_basic',
    ] + $valid,
];

$context = stream_context_create(['ssl' => ['local_cert' => $certificate, 'local_pk' => $key]]);
$server = stream_socket_server('tls://127.0.0.1:' . $port, $errorCode, $errorMessage, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);

if ($server === false) {
    fwrite(STDERR, "Cannot listen on port $port: $errorMessage\n");
    exit(1);
}

while (true) {
    $connection = @stream_socket_accept($server, -1);

    if ($connection === false) {
        continue;
    }

    stream_set_timeout($connection, 5);
    $requestLine = (string) fgets($connection);

    while (($line = fgets($connection)) !== false && trim($line) !== '') {
        // Skip the request headers.
    }

    $path = parse_url(explode(' ', $requestLine)[1] ?? '/', PHP_URL_PATH);
    $document = is_string($path) ? ($documents[$path] ?? null) : null;
    $body = $document === null ? '' : json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $status = $document === null ? '404 Not Found' : '200 OK';

    fwrite($connection, "HTTP/1.1 $status\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
    fclose($connection);
    fwrite(STDOUT, trim($requestLine) . " -> $status\n");
}
