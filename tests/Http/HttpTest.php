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

it('reports a read timeout with the connection event from the BookStack log', function (): void {
    $host = Fixtures::get();
    $socket = stream_socket_client(str_replace('http://', 'tcp://', $host->baseUrl()));
    if ($socket === false) {
        throw new RuntimeException('Cannot connect to BookStack.');
    }

    // Leave the headers open so that the server waits for the rest of the request.
    fwrite($socket, "GET / HTTP/1.1\r\n");
    $address = (string) stream_socket_get_name($socket, false);
    $lines = LogLines::when($host->runPath() . '/bookstack.log', 0, static fn (array $lines): bool => str_contains(implode("\n", $lines), $address . ' Accepted'));
    stream_set_timeout($socket, 0, 100_000);

    expect(fn () => Http::readBytes($socket))->toThrow(function (RuntimeException $error) use ($lines, $address): void {
        $events = array_filter($lines, static fn (string $line): bool => str_ends_with($line, $address . ' Accepted'));
        expect($events)->not->toBeEmpty()
            ->and($error->getMessage())->toBe(sprintf('HTTP read timed out (0 bytes, client %s). BookStack log: %s', $address, end($events)));
    });
});
