<?php

declare(strict_types=1);

/*
 * A client metadata server whose TCP connection and TLS handshake end late,
 * then whose header lines come one per second.
 *
 * The server listens with an accept queue of one connection, and keeps this
 * queue full with a connection of its own. So the kernel does not complete
 * the TCP connection of a client: the client sends its SYN again later.
 *
 * When the trigger file appears, the server removes it, waits 3.5 s, then
 * frees the queue and accepts the next connection. The TCP connection of the
 * client ends at the next SYN of the client, about 4 s after the trigger. The
 * server waits 4 s more before the TLS handshake. Then it sends the header
 * lines of a response one per second, for 12 lines, until the client closes
 * the connection.
 *
 * Without root rights, this is how the checks make the TCP connection slow.
 *
 * The server adds one JSON line to the transfer log when it accepts the
 * connection, with the seconds since the trigger, and one when the
 * connection ends, with the result of the TLS handshake.
 *
 * Usage: php cimd-slow-server.php <port> <certificate-file> <key-file> <trigger-file> <transfer-log>
 */

const CONNECT_DELAY = 3.5;
const HANDSHAKE_DELAY = 4;
const HEADER_LINES = 12;

require_once __DIR__ . '/host.php';

$port = httpFixtureArgument(1);
$certificate = httpFixtureArgument(2);
$key = httpFixtureArgument(3);
$trigger = httpFixtureArgument(4);
$transferLog = httpFixtureArgument(5);

$context = stream_context_create([
    'socket' => ['backlog' => 0],
    'ssl' => ['local_cert' => $certificate, 'local_pk' => $key],
]);
$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errorCode, $errorMessage, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);

if ($server === false) {
    fwrite(STDERR, "Cannot listen on port $port: $errorMessage\n");
    exit(1);
}

$address = stream_socket_get_name($server, false);
if ($address === false) {
    throw new RuntimeException('Cannot read the slow metadata server address.');
}

/**
 * Opens a connection to the server itself, so that the accept queue is full.
 *
 * @return resource
 */
function fillQueue(string $address)
{
    $filler = stream_socket_client('tcp://' . $address, $errorCode, $errorMessage, 5);

    if ($filler === false) {
        throw new RuntimeException("Cannot fill the accept queue: $errorMessage");
    }

    return $filler;
}

/**
 * @param array<string, mixed> $entry
 */
function logTransfer(string $transferLog, array $entry): void
{
    file_put_contents($transferLog, json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
}

/**
 * Sends the header lines one per second. Stops when the client has closed the connection.
 *
 * @param resource $connection
 */
function dripHeaders($connection): bool
{
    for ($line = 0; $line < HEADER_LINES; ++$line) {
        $bytes = $line === 0 ? "HTTP/1.1 200 OK\r\n" : 'X-Filler-' . $line . ': ' . $line . "\r\n";

        if (fwrite($connection, $bytes) !== strlen($bytes)) {
            return false;
        }

        sleep(1);
    }

    return fwrite($connection, "\r\n") === 2;
}

$filler = fillQueue($address);
echo "Listening on $address\n";

for (;;) {
    while (! is_file($trigger)) {
        usleep(50_000);
    }

    unlink($trigger);
    $triggered = microtime(true);
    usleep((int) (CONNECT_DELAY * 1_000_000));

    // Accepting the own connection frees the queue for the client.
    $own = stream_socket_accept($server, 1);
    $connection = stream_socket_accept($server, 10);
    fclose($filler);

    if ($own !== false) {
        fclose($own);
    }

    $filler = fillQueue($address);

    if ($connection === false) {
        logTransfer($transferLog, ['event' => 'no connection']);

        continue;
    }

    logTransfer($transferLog, ['event' => 'accepted', 'seconds_after_trigger' => round(microtime(true) - $triggered, 2)]);
    sleep(HANDSHAKE_DELAY);
    $handshake = stream_socket_enable_crypto($connection, true, STREAM_CRYPTO_METHOD_TLS_SERVER) === true;
    $complete = $handshake && fgets($connection) !== false && dripHeaders($connection);
    fclose($connection);
    logTransfer($transferLog, ['event' => 'closed', 'handshake' => $handshake, 'complete' => $complete]);
    fwrite(STDOUT, 'Slow connection closed, handshake ' . ($handshake ? 'done' : 'failed') . "\n");
}
