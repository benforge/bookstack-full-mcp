<?php

declare(strict_types=1);

/*
 * Serves the Client ID Metadata Documents of the HTTP checks over HTTPS.
 *
 * /client.json          A valid public client.
 * /with-query.json      A valid public client whose ID includes a query.
 * /mismatch.json        A document whose client_id is not its own URL.
 * /confidential.json    A client that asks for a secret-based authentication method.
 * /plain-http.json      A client that registers a plain HTTP redirect URI outside
 *                       loopback, next to its loopback redirect URI.
 * /web.json             A valid public client, with the redirect URIs of /client.json.
 *                       The settings do not list it as native.
 * /web-https.json       A valid public client with an HTTPS redirect URI only. The
 *                       settings do not list it as native.
 * /self-native.json     A public client whose document says it is native, with a
 *                       loopback redirect URI. The settings do not list it as native.
 * /Client.json          A valid public client, with the redirect URIs of /client.json.
 *                       Its client_id differs from the one of /client.json only by
 *                       case. The settings do not list it as native.
 * /limit.json           A valid public client of exactly 5120 bytes.
 * /over-limit.json      The same document with one more byte.
 * /oversized.json       A body of 32 MiB, sent with the chunked transfer coding, so
 *                       without a declared size.
 * /redirect.json        A redirect to /redirect-target.json.
 * /redirect-target.json A valid public client whose client_id is /redirect.json.
 * /slow-in-budget.json  A valid public client whose body stops for 1 s, sent with the
 *                       chunked transfer coding.
 * /slow-end.json        A valid public client whose body stops for 3 s, then 4 s before
 *                       its last bytes, sent with the chunked transfer coding. The last
 *                       read of the client starts before the 5 s timeout and ends after it.
 * /slow-headers.json    A valid public client whose headers come after 6 s, when the
 *                       client has not closed the connection before.
 * /dripping-headers.json A valid public client whose header lines come one per
 *                       second, for 12 lines, when the client has not closed the
 *                       connection before. Each read of the client gets data within
 *                       1 s, but the headers end after 11 s.
 * /cached.json          A valid public client, for the checks of the cache.
 * /chunked.json         A valid public client, sent in three parts with the chunked
 *                       transfer coding.
 * /short-body.json      A valid public client whose Content-Length is 64 bytes more
 *                       than its body. The server closes the connection after the body.
 * /unterminated-chunked.json
 *                       A valid public client, sent with the chunked transfer coding
 *                       but without the last chunk. The server closes the connection
 *                       after the other chunks.
 * /undelimited.json     A valid public client without Content-Length and without the
 *                       chunked transfer coding. Only the end of the connection ends it.
 * /negotiated.json      A valid public client, sent with the gzip content coding when
 *                       the request accepts gzip, else without a content coding. A
 *                       request without Accept-Encoding accepts any coding (RFC 9110,
 *                       section 12.5.3).
 * /gzip.json            A valid public client, always sent with the gzip content coding.
 * /deflate.json         A valid public client, always sent with the deflate content coding.
 * /empty-coding.json    A valid public client, sent with an empty Content-Encoding header.
 *
 * Before a body with a content coding, the server waits up to 2 s for the
 * client to close the connection. A client that refuses the coding from the
 * headers closes it before the server sends the body.
 *
 * The server answers one connection at a time, which is enough for the checks.
 * It records the path before it sends a response. After the transfer,
 * it adds one JSON line to the transfer log: the path, the
 * Accept-Encoding of the request, the content coding of the response, the
 * body bytes that the connection accepted, and whether the full body was sent.
 * A client that stops reading during the transfer leaves "complete" false.
 *
 * Usage: php cimd-server.php <port> <certificate-file> <key-file> <transfer-log>
 */

const LIMIT = 5120;
const OVERSIZED_BYTES = 32 * 1024 * 1024;
const CHUNK_BYTES = 64 * 1024;

require_once __DIR__ . '/host.php';

$port = httpFixtureArgument(1);
$certificate = httpFixtureArgument(2);
$key = httpFixtureArgument(3);
$transferLog = httpFixtureArgument(4);
$requests = fopen($transferLog . '.requests', 'wb');
if ($requests === false) {
    throw new RuntimeException('Cannot open the metadata request log.');
}

$context = stream_context_create(['ssl' => ['local_cert' => $certificate, 'local_pk' => $key]]);
$server = stream_socket_server('tls://127.0.0.1:' . $port, $errorCode, $errorMessage, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);

if ($server === false) {
    fwrite(STDERR, "Cannot listen on port $port: $errorMessage\n");
    exit(1);
}

$address = stream_socket_get_name($server, false);
if ($address === false) {
    throw new RuntimeException('Cannot read the metadata server address.');
}
echo "Listening on $address\n";
$origin = 'https://' . $address;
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
    $parts = str_split($json, max(1, (int) ceil(strlen($json) / (count($pauses) + 1))));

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

/**
 * The parts of a body with the chunked transfer coding, made while they are
 * sent, so that the pauses of a slow body stay between the chunks.
 *
 * @param iterable<string> $parts
 *
 * @return iterable<string>
 */
function chunked(iterable $parts, bool $lastChunk): iterable
{
    foreach ($parts as $part) {
        yield sprintf("%x\r\n%s\r\n", strlen($part), $part);
    }

    if ($lastChunk) {
        yield "0\r\n\r\n";
    }
}

/**
 * Whether an Accept-Encoding header accepts the gzip coding. A request without
 * the header accepts any coding.
 */
function acceptsGzip(?string $acceptEncoding): bool
{
    if ($acceptEncoding === null) {
        return true;
    }

    foreach (explode(',', $acceptEncoding) as $item) {
        $parts = explode(';', $item, 2);

        if (in_array(strtolower(trim($parts[0])), ['gzip', '*'], true)) {
            return preg_match('/q\s*=\s*([0-9.]+)/', $parts[1] ?? '', $match) !== 1 || (float) $match[1] > 0;
        }
    }

    return false;
}

/**
 * Waits up to the given seconds for the client to close the connection.
 *
 * @param resource $connection
 */
function closedByClient($connection, int $seconds): bool
{
    $read = [$connection];
    $write = null;
    $except = null;

    // The client sent its full request, so the connection becomes readable
    // only when the client closes it.
    return stream_select($read, $write, $except, $seconds) === 1 && fread($connection, 1) === '' && feof($connection);
}

$encode = static fn (array $document): string => json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

/** @var array<string, array{body: callable(): iterable<string>, declared: bool, coding?: string, headersAfter?: int, drippingHeaders?: int, chunked?: bool, lastChunk?: bool, missing?: int}> $documents */
$documents = [
    '/client.json' => ['body' => static fn (): array => [$encode($valid)], 'declared' => true],
    '/with-query.json' => ['body' => static fn (): array => [$encode([
        'client_id' => $origin . '/with-query.json?label=fixture-value',
        'redirect_uris' => ['https://client.example.test/callback'],
    ] + $valid)], 'declared' => true],
    '/mismatch.json' => ['body' => static fn (): array => [$encode(['client_id' => $origin . '/client.json'] + $valid)], 'declared' => true],
    '/confidential.json' => ['body' => static fn (): array => [$encode([
        'client_id' => $origin . '/confidential.json',
        'token_endpoint_auth_method' => 'client_secret_basic',
    ] + $valid)], 'declared' => true],
    '/plain-http.json' => ['body' => static fn (): array => [$encode([
        'client_id' => $origin . '/plain-http.json',
        'redirect_uris' => ['http://127.0.0.1/callback', 'http://client.example.test/callback'],
    ] + $valid)], 'declared' => true],
    '/web.json' => ['body' => static fn (): array => [$encode(['client_id' => $origin . '/web.json'] + $valid)], 'declared' => true],
    '/web-https.json' => ['body' => static fn (): array => [$encode([
        'client_id' => $origin . '/web-https.json',
        'redirect_uris' => ['https://client.example.test/callback'],
    ] + $valid)], 'declared' => true],
    '/self-native.json' => ['body' => static fn (): array => [$encode([
        'client_id' => $origin . '/self-native.json',
        'application_type' => 'native',
        'redirect_uris' => ['http://127.0.0.1/callback'],
    ] + $valid)], 'declared' => true],
    '/Client.json' => ['body' => static fn (): array => [$encode(['client_id' => $origin . '/Client.json'] + $valid)], 'declared' => true],
    '/limit.json' => ['body' => static fn (): array => [padded(['client_id' => $origin . '/limit.json'] + $valid, LIMIT)], 'declared' => true],
    '/over-limit.json' => ['body' => static fn (): array => [padded(['client_id' => $origin . '/over-limit.json'] + $valid, LIMIT + 1)], 'declared' => true],
    '/oversized.json' => ['body' => oversized(...), 'declared' => false, 'chunked' => true],
    '/redirect-target.json' => ['body' => static fn (): array => [$encode(['client_id' => $origin . '/redirect.json'] + $valid)], 'declared' => true],
    '/slow-in-budget.json' => ['body' => static fn (): iterable => slow(['client_id' => $origin . '/slow-in-budget.json'] + $valid, [1]), 'declared' => false, 'chunked' => true],
    '/slow-end.json' => ['body' => static fn (): iterable => slow(['client_id' => $origin . '/slow-end.json'] + $valid, [3, 4]), 'declared' => false, 'chunked' => true],
    '/slow-headers.json' => ['body' => static fn (): array => [$encode(['client_id' => $origin . '/slow-headers.json'] + $valid)], 'declared' => true, 'headersAfter' => 6],
    '/dripping-headers.json' => ['body' => static fn (): array => [$encode(['client_id' => $origin . '/dripping-headers.json'] + $valid)], 'declared' => true, 'drippingHeaders' => 12],
    '/cached.json' => ['body' => static fn (): array => [$encode(['client_id' => $origin . '/cached.json'] + $valid)], 'declared' => true],
    '/chunked.json' => ['body' => static fn (): array => str_split($encode(['client_id' => $origin . '/chunked.json'] + $valid), 100), 'declared' => false, 'chunked' => true],
    '/short-body.json' => ['body' => static fn (): array => [$encode(['client_id' => $origin . '/short-body.json'] + $valid)], 'declared' => true, 'missing' => 64],
    '/unterminated-chunked.json' => ['body' => static fn (): array => str_split($encode(['client_id' => $origin . '/unterminated-chunked.json'] + $valid), 100), 'declared' => false, 'chunked' => true, 'lastChunk' => false],
    '/undelimited.json' => ['body' => static fn (): array => [$encode(['client_id' => $origin . '/undelimited.json'] + $valid)], 'declared' => false],
    '/negotiated.json' => ['body' => static fn (): array => [$encode(['client_id' => $origin . '/negotiated.json'] + $valid)], 'declared' => true, 'coding' => 'negotiated'],
    '/gzip.json' => ['body' => static fn (): array => [$encode(['client_id' => $origin . '/gzip.json'] + $valid)], 'declared' => true, 'coding' => 'gzip'],
    '/deflate.json' => ['body' => static fn (): array => [$encode(['client_id' => $origin . '/deflate.json'] + $valid)], 'declared' => true, 'coding' => 'deflate'],
    '/empty-coding.json' => ['body' => static fn (): array => [$encode(['client_id' => $origin . '/empty-coding.json'] + $valid)], 'declared' => true, 'coding' => ''],
];

/**
 * Sends the header lines one per second, after filler lines up to the given
 * number of lines. Stops when the client has closed the connection.
 *
 * @param resource $connection
 */
function sendDripping($connection, string $headers, int $lines): bool
{
    $parts = explode("\r\n", rtrim($headers, "\r\n"));

    for ($filler = count($parts); $filler < $lines; ++$filler) {
        $parts[] = 'X-Filler-' . $filler . ': ' . $filler;
    }

    foreach ($parts as $index => $line) {
        if ($index > 0 && closedByClient($connection, 1)) {
            return false;
        }

        if (send($connection, $line . "\r\n") !== strlen($line) + 2) {
            return false;
        }
    }

    return send($connection, "\r\n") === 2;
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
        $result = fwrite($connection, substr($bytes, $written));

        if ($result === false || $result === 0) {
            break;
        }

        $written += $result;
    }

    return $written;
}

for (;;) {
    $connection = stream_socket_accept($server, -1);

    if ($connection === false) {
        continue;
    }

    stream_set_timeout($connection, 5);
    $requestLine = (string) fgets($connection);
    $acceptEncoding = null;

    while (($line = fgets($connection)) !== false && trim($line) !== '') {
        $header = explode(':', $line, 2);

        if (count($header) === 2 && strcasecmp(trim($header[0]), 'Accept-Encoding') === 0) {
            $acceptEncoding = trim($header[1]);
        }
    }

    $path = parse_url(explode(' ', $requestLine)[1] ?? '/', PHP_URL_PATH);
    $document = is_string($path) ? ($documents[$path] ?? null) : null;

    if (is_string($path) && ($document !== null || $path === '/redirect.json')) {
        if (fwrite($requests, $path . "\n") !== strlen($path) + 1 || ! fflush($requests)) {
            throw new RuntimeException('Cannot record the metadata request.');
        }
    }

    if ($path === '/redirect.json') {
        send($connection, "HTTP/1.1 302 Found\r\nLocation: $origin/redirect-target.json\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        fclose($connection);
        file_put_contents($transferLog, json_encode([
            'path' => $path,
            'accept_encoding' => $acceptEncoding,
            'content_encoding' => null,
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
    $coding = $document['coding'] ?? null;

    if ($coding === 'negotiated') {
        $coding = acceptsGzip($acceptEncoding) ? 'gzip' : null;
    }

    if ($coding !== null) {
        $json = implode('', [...$chunks]);
        $compressed = match ($coding) {
            '' => $json,
            'gzip' => gzencode($json),
            default => gzcompress($json),
        };
        if ($compressed === false) {
            throw new RuntimeException('Cannot compress the test response.');
        }

        $chunks = [$compressed];
        $headers .= "Content-Encoding: $coding\r\n";
    }

    if ($document['chunked'] ?? false) {
        $chunks = chunked($chunks, $document['lastChunk'] ?? true);
        $headers .= "Transfer-Encoding: chunked\r\n";
    }

    if ($document['declared']) {
        $chunks = [...$chunks];
        $headers .= 'Content-Length: ' . (array_sum(array_map(strlen(...), $chunks)) + ($document['missing'] ?? 0)) . "\r\n";
    }

    $closedBeforeHeaders = isset($document['headersAfter']) && closedByClient($connection, $document['headersAfter']);
    if (isset($document['drippingHeaders'])) {
        $complete = sendDripping($connection, $headers, $document['drippingHeaders']);
    } else {
        $complete = ! $closedBeforeHeaders && send($connection, $headers . "\r\n") === strlen($headers) + 2;
    }
    $sent = 0;

    if ($complete && $coding !== null && closedByClient($connection, 2)) {
        $complete = false;
    }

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
        'accept_encoding' => $acceptEncoding,
        'content_encoding' => $coding,
        'declared_size' => $document['declared'],
        'body_bytes_sent' => $sent,
        'complete' => $complete,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    fwrite(STDOUT, trim($requestLine) . ' -> 200 OK, ' . $sent . ' body bytes' . ($complete ? '' : ', stopped by the client') . "\n");
}
