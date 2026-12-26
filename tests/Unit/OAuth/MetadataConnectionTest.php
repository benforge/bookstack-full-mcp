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
 * A free local TCP address: no server listens on it.
 */
function closedTcpAddress(): string
{
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $address = $server === false ? false : stream_socket_get_name($server, false);

    if ($server === false || $address === false) {
        throw new RuntimeException('Cannot find a free local TCP address.');
    }

    fclose($server);

    return $address;
}

/**
 * A local TCP server in its own process. It accepts one connection, sends
 * nothing, and closes the connection after 2 s. A client that does not stop
 * at its own deadline fails after 2 s, so it does not wait without end.
 *
 * @return array{resource, string} the process and the address of the server
 */
function closingTcpServer(): array
{
    $code = '$server = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($server, false), PHP_EOL; '
        . '$connection = stream_socket_accept($server, 10); usleep(2_000_000);';
    $process = proc_open([PHP_BINARY, '-d', 'pcov.enabled=0', '-r', $code], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    $address = is_resource($process) ? trim((string) fgets($pipes[1])) : '';

    if (!is_resource($process) || $address === '') {
        throw new RuntimeException('Cannot start the local TCP server.');
    }

    return [$process, $address];
}

/**
 * @param resource $process
 */
function stopTcpServer($process): void
{
    proc_terminate($process);
    proc_close($process);
}

it('stops the TLS handshake at the deadline', function (): void {
    [$process, $address] = closingTcpServer();
    $started = microtime(true);

    expect(fn (): mixed => MetadataConnection::open("https://{$address}/client.json", $started + 0.5))
        ->toThrow(InvalidClientMetadata::class, 'the document takes longer than the response timeout');
    expect(microtime(true) - $started)->toBeGreaterThan(0.45)->toBeLessThan(1.5);

    stopTcpServer($process);
});

it('does not connect when the deadline has passed', function (): void {
    [$process, $address] = closingTcpServer();
    $started = microtime(true);

    expect(fn (): mixed => MetadataConnection::open("https://{$address}/client.json", $started - 1))
        ->toThrow(InvalidClientMetadata::class, 'the document takes longer than the response timeout');
    expect(microtime(true) - $started)->toBeLessThan(0.2);

    stopTcpServer($process);
});

it('refuses a document whose server refuses the connection, before the deadline', function (): void {
    $address = closedTcpAddress();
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
    [$process, $address] = closingTcpServer();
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
    stopTcpServer($process);
});
