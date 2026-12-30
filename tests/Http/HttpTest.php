<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Http;
use BookStackFullMcp\Tests\Http\Support\LogLines;

it('reports an empty HTTP response when the server closes the connection', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    if ($server === false) {
        throw new RuntimeException('Cannot start the test server.');
    }

    try {
        $url = 'http://' . stream_socket_get_name($server, false);
        $close = static function () use ($server): void {
            $client = stream_socket_accept($server, 1);
            if ($client === false) {
                throw new RuntimeException('Cannot accept the test request.');
            }

            stream_get_line($client, 4096, "\r\n\r\n");
            fclose($client);
        };

        expect(fn () => Http::parallel([['GET', $url, [], null]], beforeRead: $close))
            ->toThrow(RuntimeException::class, 'Empty HTTP response');
    } finally {
        fclose($server);
    }
});

/**
 * A loopback client address with a free port. A test that connects twice from
 * it makes two connections with the same address in the BookStack log.
 */
function reusedClientAddress(): string
{
    $address = sprintf('127.%d.%d.%d', random_int(1, 254), random_int(0, 255), random_int(1, 254));
    $probe = stream_socket_server('tcp://' . $address . ':0');
    if ($probe === false) {
        throw new RuntimeException('Cannot find a free client port.');
    }

    $name = (string) stream_socket_get_name($probe, false);
    fclose($probe);

    return $name;
}

/**
 * @return resource
 */
function connectFrom(string $clientAddress)
{
    $context = stream_context_create(['socket' => ['bindto' => $clientAddress, 'so_reuseaddr' => true]]);
    $url = str_replace('http://', 'tcp://', Fixtures::get()->baseUrl());
    $socket = stream_socket_client($url, $code, $message, 10, STREAM_CLIENT_CONNECT, $context);
    if ($socket === false) {
        throw new RuntimeException('Cannot connect to BookStack: ' . $message);
    }

    return $socket;
}

function bookStackLog(): string
{
    return Fixtures::get()->runPath() . '/bookstack.log';
}

/**
 * Sends one complete request from the client address, reads the response and
 * waits until the log has the Closing event of the connection.
 */
function finishedConnection(string $clientAddress): void
{
    $socket = connectFrom($clientAddress);
    fwrite($socket, "GET / HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
    stream_get_contents($socket);
    fclose($socket);

    $closing = $clientAddress . ' Closing';
    $lines = LogLines::when(bookStackLog(), 0, static fn (array $lines): bool => str_contains(implode("\n", $lines), $closing));
    expect(implode("\n", $lines))->toContain($closing);
}

it('reports a read timeout with the connection event from the BookStack log', function (): void {
    $address = reusedClientAddress();
    finishedConnection($address);
    $socket = connectFrom($address);

    // Leave the headers open so that the server waits for the rest of the request.
    fwrite($socket, "GET / HTTP/1.1\r\n");
    $accepted = $address . ' Accepted';
    $lines = LogLines::when(bookStackLog(), 0, static fn (array $lines): bool => str_contains(implode("\n", $lines), $accepted));
    $events = array_filter($lines, static fn (string $line): bool => str_ends_with($line, $accepted));
    expect($events)->toHaveCount(1);
    stream_set_timeout($socket, 0, 100_000);

    // The server can log Closing as soon as the client closes the socket.
    $prefix = sprintf('HTTP read timed out (0 bytes, client %s). BookStack log: %s', $address, end($events));
    expect(fn () => Http::readBytes($socket))->toThrow(function (RuntimeException $error) use ($prefix, $address): void {
        expect($error->getMessage())->toMatch('/^' . preg_quote($prefix, '/') . '(?: \| [^|]+ ' . preg_quote($address, '/') . ' Closing)?$/D');
    });
});

it('does not report the events of an earlier connection from the same client address', function (): void {
    $address = reusedClientAddress();
    finishedConnection($address);
    clearstatcache(true, bookStackLog());
    $start = (int) filesize(bookStackLog());
    $socket = connectFrom($address);
    fwrite($socket, "GET / HTTP/1.1\r\n");
    $accepted = $address . ' Accepted';
    $lines = LogLines::when(bookStackLog(), $start, static fn (array $lines): bool => str_contains(implode("\n", $lines), $accepted));
    expect(implode("\n", $lines))->toContain($accepted);
    stream_set_timeout($socket, 0, 100_000);

    expect(fn () => Http::readBytes($socket))->toThrow(function (RuntimeException $error) use ($address): void {
        expect(substr_count($error->getMessage(), $address . ' Accepted'))->toBe(1);
    });
});
