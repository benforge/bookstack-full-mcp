<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\InvalidClientMetadata;
use BookStackFullMcp\OAuth\MetadataFetch;
use BookStackFullMcp\OAuth\MetadataTransfer;

/*
 * The HTTP checks prove the behaviour of the transfer with a real metadata
 * server. These tests check each curl option that the module sets.
 */

it('sets the curl options of a bounded HTTPS request without redirect, proxy or content coding', function (): void {
    $options = MetadataFetch::options('https://client.example.test/client.json', new MetadataTransfer(5120));

    expect(array_diff_key($options, [CURLOPT_HEADERFUNCTION => true, CURLOPT_WRITEFUNCTION => true]))->toBe([
        CURLOPT_URL => 'https://client.example.test/client.json',
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROXY => '',
        CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'Accept-Encoding: identity'],
        CURLOPT_USERAGENT => 'BookStack-Full-MCP',
        CURLOPT_TIMEOUT_MS => 5000,
        CURLOPT_NOSIGNAL => true,
    ]);
});

it('gives the head and the body to the transfer', function (): void {
    $transfer = new MetadataTransfer(5120);
    $options = MetadataFetch::options('https://client.example.test/client.json', $transfer);
    $handle = curl_init();
    assert($handle instanceof CurlHandle && is_callable($options[CURLOPT_HEADERFUNCTION]) && is_callable($options[CURLOPT_WRITEFUNCTION]));

    foreach (["HTTP/1.1 200 OK\r\n", "Content-Length: 2\r\n", "\r\n"] as $line) {
        $options[CURLOPT_HEADERFUNCTION]($handle, $line);
    }

    expect($options[CURLOPT_WRITEFUNCTION]($handle, '{}'))->toBe(2)
        ->and($transfer->document(CURLE_OK))->toBe('{}');
});

it('refuses a document whose server refuses the connection, with a stable reason', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $address = $server === false ? false : stream_socket_get_name($server, false);
    assert($server !== false && is_string($address));
    fclose($server);
    $started = microtime(true);

    expect(fn (): string => MetadataFetch::document("https://{$address}/client.json"))
        ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: the metadata document cannot be fetched.');
    expect(microtime(true) - $started)->toBeLessThan(1.0);
});

it('refuses a plain HTTP URL without a connection', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $address = $server === false ? false : stream_socket_get_name($server, false);
    assert($server !== false && is_string($address));

    expect(fn (): string => MetadataFetch::document("http://{$address}/client.json"))
        ->toThrow(InvalidClientMetadata::class, 'the metadata document cannot be fetched');

    // The server got no connection to accept.
    $read = [$server];
    $write = null;
    $except = null;

    expect(stream_select($read, $write, $except, 0))->toBe(0);
    fclose($server);
});

it('refuses a URL that curl cannot take, without a connection', function (): void {
    $server = stream_socket_server('tcp://127.0.0.1:0');
    $address = $server === false ? false : stream_socket_get_name($server, false);
    assert($server !== false && is_string($address));

    // libcurl refuses a string option longer than 8 000 000 bytes.
    expect(fn (): string => MetadataFetch::document("https://{$address}/" . str_repeat('a', 8_000_000)))
        ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: the metadata document cannot be fetched.');

    $read = [$server];
    $write = null;
    $except = null;

    expect(stream_select($read, $write, $except, 0))->toBe(0);
    fclose($server);
});

it('connects only to the checked address, whatever the host of the URL resolves to', function (?string $address, array $connectTo): void {
    $options = MetadataFetch::options('https://client.example.test/client.json', new MetadataTransfer(5120), $address);

    expect(array_key_exists(CURLOPT_CONNECT_TO, $options) ? $options[CURLOPT_CONNECT_TO] : [])->toBe($connectTo);
})->with([
    'an IPv4 address' => ['93.184.215.14', ['::93.184.215.14:']],
    'an IPv6 address' => ['2606:4700:4700::1111', ['::[2606:4700:4700::1111]:']],
    'no checked address, for a listed origin' => [null, []],
]);

it('connects to the checked address of a host name that does not resolve', function (): void {
    // A server that accepts one connection, says so, and closes it.
    $script = '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n";'
        . ' $c = stream_socket_accept($s, 10); echo $c === false ? "none\n" : "accepted\n";';
    $process = proc_open([PHP_BINARY, '-r', $script], [1 => ['pipe', 'w']], $pipes);
    assert(is_resource($process));
    $address = trim((string) fgets($pipes[1]));
    $port = substr($address, (int) strrpos($address, ':') + 1);

    try {
        expect(fn (): string => MetadataFetch::document("https://pinned.invalid:{$port}/client.json", '127.0.0.1'))
            ->toThrow(InvalidClientMetadata::class, 'the metadata document cannot be fetched');
        expect(trim((string) fgets($pipes[1])))->toBe('accepted');
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
});
