<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\InvalidClientMetadata;
use BookStackFullMcp\OAuth\MetadataAddress;

/*
 * For an origin that the administrator did not list, the module resolves the
 * host of the metadata URL, refuses it when an address is internal, and
 * connects only to the address that it checked.
 */

/*
 * Each data set gives the addresses of a host, separated by spaces.
 */

it('connects to the first address of a host whose addresses are all public', function (string $addresses, string $chosen): void {
    expect(MetadataAddress::choose(explode(' ', $addresses)))->toBe($chosen);
})->with([
    'one IPv4 address' => ['93.184.215.14', '93.184.215.14'],
    'two IPv4 addresses' => ['93.184.215.14 8.8.8.8', '93.184.215.14'],
    'one IPv6 address' => ['2606:4700:4700::1111', '2606:4700:4700::1111'],
]);

it('refuses a host with an internal address, in any position', function (string $addresses): void {
    expect(fn (): string => MetadataAddress::choose(explode(' ', $addresses)))
        ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: the host of the metadata URL has an internal address.');
})->with([
    'only' => ['127.0.0.1'],
    'first' => ['10.0.0.1 93.184.215.14'],
    'last' => ['93.184.215.14 8.8.8.8 169.254.169.254'],
]);

it('refuses a host without an address', function (): void {
    expect(fn (): string => MetadataAddress::choose([]))
        ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: the host of the metadata URL has no address.');
});

it('resolves the host of a metadata URL', function (string $host, array $addresses): void {
    expect(MetadataAddress::resolve($host))->toBe($addresses);
})->with([
    'a short IPv4 form' => ['127.1', ['127.0.0.1']],
    'an IPv4 address' => ['93.184.215.14', ['93.184.215.14']],
    'an IPv6 address in brackets' => ['[2606:4700:4700::1111]', ['2606:4700:4700::1111']],
    'the IPv6 loopback in brackets' => ['[::1]', ['::1']],
    'a name that does not resolve' => ['no-client.invalid', []],
    'an invalid name' => ['bad_name!.example.test', []],
    'empty' => ['', []],
]);

/*
 * The hosts file of a machine can give localhost more than one entry, in
 * each family. The module guarantees only loopback addresses.
 */
it('resolves localhost to loopback addresses only', function (): void {
    $addresses = MetadataAddress::resolve('localhost');

    expect($addresses)->not->toBeEmpty();

    foreach ($addresses as $address) {
        expect($address === '::1' || str_starts_with($address, '127.'))->toBeTrue();
    }
});

it('refuses a metadata URL whose host name has no address in either family', function (): void {
    expect(fn (): string => MetadataAddress::checked('https://no-client.invalid/client.json'))
        ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: the host of the metadata URL has no address.');
});

it('resolves a host name longer than a DNS name without a PHP warning', function (): void {
    set_error_handler(static function (int $severity, string $message): never {
        throw new ErrorException($message, severity: $severity);
    });

    try {
        expect(MetadataAddress::resolve(str_repeat('a', 300) . '.example.test'))->toBe([]);
    } finally {
        restore_error_handler();
    }
});

it('checks the host of a metadata URL', function (string $url, string $address): void {
    expect(MetadataAddress::checked($url))->toBe($address);
})->with([
    'an IPv4 address' => ['https://93.184.215.14/client.json', '93.184.215.14'],
    'an IPv6 address with a port' => ['https://[2606:4700:4700::1111]:8443/client.json', '2606:4700:4700::1111'],
]);

it('refuses a metadata URL whose host is internal', function (string $url): void {
    expect(fn (): string => MetadataAddress::checked($url))
        ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: the host of the metadata URL has an internal address.');
})->with([
    'localhost' => ['https://localhost:8444/client.json'],
    'a loopback address' => ['https://127.0.0.1/client.json'],
    'a short IPv4 form' => ['https://127.1/client.json'],
    'the IPv6 loopback' => ['https://[::1]:8444/client.json'],
    'an IPv4-mapped loopback' => ['https://[::ffff:127.0.0.1]/client.json'],
]);

it('refuses a metadata URL without a host', function (): void {
    expect(fn (): string => MetadataAddress::checked('client.json'))
        ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: the host of the metadata URL has no address.');
});
