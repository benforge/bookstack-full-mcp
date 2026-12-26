<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\InvalidClientMetadata;
use BookStackFullMcp\OAuth\MetadataConnection;

/*
 * BookStack turns PHP warnings into exceptions. These tests do the same while
 * the module opens a connection.
 */
beforeEach(function (): void {
    set_error_handler(static function (int $level, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $level, $file, $line);
    });
});

afterEach(function (): void {
    restore_error_handler();
});

/**
 * A local TCP server that accepts connections but never answers, so a TLS
 * handshake with it never ends.
 *
 * @return array{resource, string}
 */
function silentTcpServer(): array
{
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $address = $server === false ? false : stream_socket_get_name($server, false);

    if ($server === false || $address === false) {
        throw new RuntimeException('Cannot start the local TCP server.');
    }

    return [$server, $address];
}

it('stops the TLS handshake at the deadline', function (): void {
    [$server, $address] = silentTcpServer();
    $started = microtime(true);

    expect(fn (): mixed => MetadataConnection::open("https://{$address}/client.json", $started + 0.5))
        ->toThrow(InvalidClientMetadata::class, 'the document takes longer than the response timeout');
    expect(microtime(true) - $started)->toBeGreaterThan(0.45)->toBeLessThan(1.5);

    fclose($server);
});

it('does not connect when the deadline has passed', function (): void {
    [$server, $address] = silentTcpServer();

    expect(fn (): mixed => MetadataConnection::open("https://{$address}/client.json", microtime(true) - 1))
        ->toThrow(InvalidClientMetadata::class, 'the document takes longer than the response timeout');

    // The server has no connection to accept.
    $read = [$server];
    $write = null;
    $except = null;
    expect(stream_select($read, $write, $except, 0, 200_000))->toBe(0);

    fclose($server);
});

it('refuses a document whose server refuses the connection, before the deadline', function (): void {
    [$server, $address] = silentTcpServer();
    fclose($server);
    $started = microtime(true);

    expect(fn (): mixed => MetadataConnection::open("https://{$address}/client.json", $started + 5))
        ->toThrow(InvalidClientMetadata::class, 'the metadata document cannot be fetched');
    expect(microtime(true) - $started)->toBeLessThan(1.0);
});

it('refuses a URL without a host', function (): void {
    expect(fn (): mixed => MetadataConnection::open('https:///client.json', microtime(true) + 5))
        ->toThrow(InvalidClientMetadata::class, 'the metadata document cannot be fetched');
});
