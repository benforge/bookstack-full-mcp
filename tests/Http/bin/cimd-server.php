<?php

declare(strict_types=1);

/*
 * Serves the Client ID Metadata Documents of the HTTP checks over HTTPS.
 *
 * /client.json          A valid public client.
 * /mismatch.json        A document whose client_id is not its own URL.
 * /confidential.json    A client that asks for a secret-based authentication method.
 * /limit.json           A valid public client of exactly 5120 bytes, without a declared size.
 * /over-limit.json      The same document with one more byte, without a declared size.
 * /oversized.json       A body of 32 MiB, without a declared size.
 * /redirect.json        A redirect to /redirect-target.json.
 * /redirect-target.json A valid public client whose client_id is /redirect.json.
 * /slow-in-budget.json  A valid public client whose body stops for 1 s, without a declared size.
 * /slow-end.json        A valid public client whose body stops for 3 s, then 4 s before
 *                       its last bytes, without a declared size. The last read of the
 *                       client starts before the 5 s timeout and ends after it.
 *
 * The server answers one connection at a time, which is enough for the checks.
 * For each request, it adds one JSON line to the transfer log: the path, the
 * body bytes that the connection accepted, and whether the full body was sent.
 * A client that stops reading during the transfer leaves "complete" false.
 *
 * Usage: php cimd-server.php <port> <certificate-file> <key-file> <transfer-log>
 */

const LIMIT = 5120;
const OVERSIZED_BYTES = 32 * 1024 * 1024;
const CHUNK_BYTES = 64 * 1024;

[, $port, $certificate, $key, $transferLog] = $argv;

$origin = 'https://127.0.0.1:' . $port;
$valid = [
    'client_id' => $origin . '/client.json',
    'client_name' => 'BookStack Full MCP test client',
    'redirect_uris' => ['http://127.0.0.1/callback', 'https://client.example.test/callback'],
    'grant_types' => ['authorization_code', 'refresh_token'],
    'response_types' => ['code'],
    'token_endpoint_auth_method' => 'none',
];

/**
 * A valid document of the given size, padded with trailing JSON whitespace.
 *
 * @param array<string, mixed> $document
 */
function padded(array $document, int $bytes): string
{
    $json = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    return $json . str_repeat(' ', $bytes - strlen($json));
}

/**
 * A valid document of the given URL, sent in parts with a pause in seconds
 * after each part but the last one.
 *
 * @param array<string, mixed> $document
 * @param list<int>            $pauses
 *
 * @return iterable<string>
 */
function slow(array $document, array $pauses): iterable
{
    $json = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $parts = str_split($json, (int) ceil(strlen($json) / (count($pauses) + 1)));

    foreach ($parts as $index => $part) {
        yield $part;

        if (isset($pauses[$index])) {
            sleep($pauses[$index]);
        }
    }
}

/**
 * Each body is a list of chunks, so that a large body is never in memory at once.
 *
 * @return iterable<string>
 */
function oversized(): iterable
{
    yield '{"client_name":"';

    $chunk = str_repeat('a', CHUNK_BYTES);

    for ($sent = 0; $sent < OVERSIZED_BYTES; $sent += CHUNK_BYTES) {
        yield $chunk;
    }

    yield '"}';
}

$encode = static fn (array $document): string => json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

/** @var array<string, array{body: callable(): iterable<string>, declared: bool}> $documents */
$documents = [
    '/client.json' => ['body' => static fn (): array => [$encode($valid)], 'declared' => true],
    '/mismatch.json' => ['body' => static fn (): array => [$encode(['client_id' => $origin . '/client.json'] + $valid)], 'declared' => true],
    '/confidential.json' => ['body' => static fn (): array => [$encode([
        'client_id' => $origin . '/confidential.json',
        'token_endpoint_auth_method' => 'client_secret_basic',
    ] + $valid)], 'declared' => true],
    '/limit.json' => ['body' => static fn (): array => [padded(['client_id' => $origin . '/limit.json'] + $valid, LIMIT)], 'declared' => false],
    '/over-limit.json' => ['body' => static fn (): array => [padded(['client_id' => $origin . '/over-limit.json'] + $valid, LIMIT + 1)], 'declared' => false],
    '/oversized.json' => ['body' => oversized(...), 'declared' => false],
    '/redirect-target.json' => ['body' => static fn (): array => [$encode(['client_id' => $origin . '/redirect.json'] + $valid)], 'declared' => true],
    '/slow-in-budget.json' => ['body' => static fn (): iterable => slow(['client_id' => $origin . '/slow-in-budget.json'] + $valid, [1]), 'declared' => false],
    '/slow-end.json' => ['body' => static fn (): iterable => slow(['client_id' => $origin . '/slow-end.json'] + $valid, [3, 4]), 'declared' => false],
];

$context = stream_context_create(['ssl' => ['local_cert' => $certificate, 'local_pk' => $key]]);
$server = stream_socket_server('tls://127.0.0.1:' . $port, $errorCode, $errorMessage, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);

if ($server === false) {
    fwrite(STDERR, "Cannot listen on port $port: $errorMessage\n");
    exit(1);
}

/**
 * Writes all the bytes, or stops when the client no longer reads or has closed the connection.
 *
 * @param resource $connection
 */
function send($connection, string $bytes): int
{
    $written = 0;

    while ($written < strlen($bytes)) {
        $result = @fwrite($connection, substr($bytes, $written));

        if ($result === false || $result === 0) {
            break;
        }

        $written += $result;
    }

    return $written;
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

    if ($path === '/redirect.json') {
        send($connection, "HTTP/1.1 302 Found\r\nLocation: $origin/redirect-target.json\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        fclose($connection);
        file_put_contents($transferLog, json_encode([
            'path' => $path,
            'declared_size' => true,
            'body_bytes_sent' => 0,
            'complete' => true,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
        fwrite(STDOUT, trim($requestLine) . " -> 302 Found\n");

        continue;
    }

    if ($document === null) {
        send($connection, "HTTP/1.1 404 Not Found\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        fclose($connection);
        fwrite(STDOUT, trim($requestLine) . " -> 404 Not Found\n");

        continue;
    }

    // Only a body with a declared size is in memory at once. The others are
    // sent while they are made, with their pauses.
    $chunks = $document['body']();
    $headers = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nConnection: close\r\n";

    if ($document['declared']) {
        $chunks = [...$chunks];
        $headers .= 'Content-Length: ' . array_sum(array_map(strlen(...), $chunks)) . "\r\n";
    }

    $complete = send($connection, $headers . "\r\n") === strlen($headers) + 2;
    $sent = 0;

    foreach ($complete ? $chunks : [] as $chunk) {
        $written = send($connection, $chunk);
        $sent += $written;

        if ($written < strlen($chunk)) {
            $complete = false;

            break;
        }
    }

    fclose($connection);
    file_put_contents($transferLog, json_encode([
        'path' => $path,
        'declared_size' => $document['declared'],
        'body_bytes_sent' => $sent,
        'complete' => $complete,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    fwrite(STDOUT, trim($requestLine) . ' -> 200 OK, ' . $sent . ' body bytes' . ($complete ? '' : ', stopped by the client') . "\n");
}
