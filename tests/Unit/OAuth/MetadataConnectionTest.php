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

it('asks for the document without a content coding and closes the connection after the response', function (): void {
    expect(MetadataConnection::request(['host' => 'client.example.test', 'path' => '/oauth/client.json']))->toBe(implode("\r\n", [
        'GET /oauth/client.json HTTP/1.1',
        'Host: client.example.test',
        'Accept: application/json',
        'Accept-Encoding: identity',
        'Connection: close',
        'User-Agent: BookStack-Full-MCP',
        '',
        '',
    ]));
});

it('sends the port and the query of the document URL', function (): void {
    $request = MetadataConnection::request(['host' => 'client.example.test', 'port' => 8443, 'path' => '/client.json', 'query' => 'v=2']);

    expect(explode("\r\n", $request, 3))->toMatchArray(['GET /client.json?v=2 HTTP/1.1', 'Host: client.example.test:8443']);
});

it('asks for the root path of a URL without a path', function (): void {
    expect(explode("\r\n", MetadataConnection::request(['host' => 'client.example.test']), 2)[0])->toBe('GET / HTTP/1.1');
});

it('applies a read timeout in seconds and microseconds to the connection', function (): void {
    [$server, $address] = silentTcpServer();
    $connection = stream_socket_client('tcp://' . $address);
    if (!is_resource($connection)) {
        throw new RuntimeException('Cannot connect to the local TCP server.');
    }

    expect(MetadataConnection::setReadTimeout($connection, 0.25))->toBeTrue();
    $started = microtime(true);
    // The read gives no data: false or an empty string, by PHP version.
    expect(fread($connection, 1))->toBeIn([false, ''])
        ->and(stream_get_meta_data($connection)['timed_out'])->toBeTrue()
        ->and(microtime(true) - $started)->toBeGreaterThan(0.2)->toBeLessThan(0.6);

    fclose($connection);
    fclose($server);
});
