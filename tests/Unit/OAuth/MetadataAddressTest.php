<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\Deadline;
use BookStackFullMcp\OAuth\InvalidClientMetadata;
use BookStackFullMcp\OAuth\MetadataAddress;
use BookStackFullMcp\OAuth\NameResolver;
use BookStackFullMcp\Tests\Unit\OAuth\DnsServer;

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

/**
 * A resolver without a name server: it refuses every host name, so a test
 * that gets an address from it proves that the module asked no server.
 */
function noNameServer(): NameResolver
{
    return new NameResolver([]);
}

/**
 * Runs the check with a resolver that asks one DNS server of the tests.
 *
 * @param array<string, array<string, mixed>> $answers
 * @param Closure(NameResolver): void $check
 */
function withNameServer(array $answers, Closure $check): void
{
    $server = DnsServer::start($answers);

    try {
        $check(new NameResolver([$server->endpoint]));
    } finally {
        $server->stop();
    }
}

it('gives an IP address as its own address, without a name server', function (string $host, array $addresses): void {
    expect(MetadataAddress::resolve($host, noNameServer(), Deadline::in(5000)))->toBe($addresses);
})->with([
    'an IPv4 address' => ['93.184.215.14', ['93.184.215.14']],
    'an IPv6 address in brackets' => ['[2606:4700:4700::1111]', ['2606:4700:4700::1111']],
    'the IPv6 loopback in brackets' => ['[::1]', ['::1']],
    'a short IPv4 form' => ['127.1', ['127.0.0.1']],
    'one number' => ['2130706433', ['127.0.0.1']],
    'hexadecimal and octal parts' => ['0x7F.0.00.01', ['127.0.0.1']],
    'three parts' => ['10.1.258', ['10.1.1.2']],
    'a last dot' => ['8.8.8.8.', ['8.8.8.8']],
    'a hexadecimal prefix only' => ['0x.0x', ['0.0.0.0']],
    'the largest number' => ['4294967295', ['255.255.255.255']],
    'the largest last part of two' => ['1.16777215', ['1.255.255.255']],
]);

/*
 * A host whose last label is a number is an IPv4 address in the URL
 * Standard of WHATWG. When it is not a valid one, it has no address.
 */
it('gives no address to a host that ends in a number but is not an IPv4 address', function (string $host): void {
    expect(MetadataAddress::resolve($host, noNameServer(), Deadline::in(5000)))->toBe([]);
})->with([
    'five parts' => ['1.2.3.4.5'],
    'a part over 255' => ['256.1.1.1'],
    'a last part too large' => ['1.2.3.256'],
    'a number too large' => ['4294967296'],
    'a last part of two too large' => ['1.16777216'],
    'an invalid octal part' => ['08.1'],
    'an empty part' => ['1..1'],
    'a name before a number' => ['example.123'],
    'a very long number' => ['0x' . str_repeat('f', 40)],
    'a hexadecimal last part' => ['example.0x1'],
    'a last empty part and a dot' => ['1.2.3.4..'],
]);

it('gives no address to a value that is not a host name, without a name server', function (string $host): void {
    expect(MetadataAddress::resolve($host, noNameServer(), Deadline::in(5000)))->toBe([]);
})->with([
    'an invalid name' => ['bad_name!.example.test'],
    'empty' => [''],
    'an empty label' => ['a..example.test'],
    'a label of 64 characters' => [str_repeat('a', 64) . '.example.test'],
    'a name of 254 characters' => [str_repeat('a.', 126) . 'aa'],
    'a first dot' => ['.example.test'],
]);

it('asks the name servers for a host name of 253 characters, and labels of 63', function (): void {
    $host = str_repeat('a', 63) . '.' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 61);
    withNameServer([strtolower($host) . ' 1' => ['records' => [[$host, 1, '93.184.215.14']]]], function (NameResolver $names) use ($host): void {
        expect(MetadataAddress::resolve($host, $names, Deadline::in(2000)))->toBe(['93.184.215.14'])
            ->and(MetadataAddress::resolve($host . '.', $names, Deadline::in(2000)))->toBe(['93.184.215.14']);
    });
});

it('gives the addresses of both families of a host name', function (): void {
    withNameServer([
        'dual.example.test 1' => ['records' => [['dual.example.test', 1, '93.184.215.14']]],
        'dual.example.test 28' => ['records' => [['dual.example.test', 28, '2606:4700:4700::1111']]],
    ], function (NameResolver $names): void {
        expect(MetadataAddress::resolve('Dual.Example.Test', $names, Deadline::in(2000)))->toBe(['93.184.215.14', '2606:4700:4700::1111']);
    });
});

it('connects to the IPv6 address of a host name that has only IPv6 addresses', function (): void {
    withNameServer([
        'v6.example.test 28' => ['records' => [['v6.example.test', 28, '2606:4700:4700::1111'], ['v6.example.test', 28, '2001:4860:4860::8888']]],
    ], function (NameResolver $names): void {
        expect(MetadataAddress::checked('https://v6.example.test/client.json', $names, Deadline::in(2000)))->toBe('2606:4700:4700::1111');
    });
});

it('refuses a host name with one internal address in either family', function (string $ipv4, string $ipv6): void {
    withNameServer([
        'dual.example.test 1' => ['records' => [['dual.example.test', 1, '93.184.215.14'], ['dual.example.test', 1, $ipv4]]],
        'dual.example.test 28' => ['records' => [['dual.example.test', 28, $ipv6], ['dual.example.test', 28, '2606:4700:4700::1111']]],
    ], function (NameResolver $names): void {
        expect(fn (): string => MetadataAddress::checked('https://dual.example.test/client.json', $names, Deadline::in(2000)))
            ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: the host of the metadata URL has an internal address.');
    });
})->with([
    'an internal IPv4 address' => ['10.0.0.1', '2001:4860:4860::8888'],
    'an internal IPv6 address' => ['8.8.8.8', 'fd00::1'],
]);

it('refuses a metadata URL whose host name has no address in either family', function (): void {
    withNameServer([], function (NameResolver $names): void {
        expect(fn (): string => MetadataAddress::checked('https://no-client.example.test/client.json', $names, Deadline::in(2000)))
            ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: the host of the metadata URL has no address.');
    });
});

it('checks the host of a metadata URL', function (string $url, string $address): void {
    expect(MetadataAddress::checked($url, noNameServer(), Deadline::in(5000)))->toBe($address);
})->with([
    'an IPv4 address' => ['https://93.184.215.14/client.json', '93.184.215.14'],
    'an IPv6 address with a port' => ['https://[2606:4700:4700::1111]:8443/client.json', '2606:4700:4700::1111'],
]);

it('refuses a metadata URL whose host is internal', function (string $url): void {
    expect(fn (): string => MetadataAddress::checked($url, noNameServer(), Deadline::in(5000)))
        ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: the host of the metadata URL has an internal address.');
})->with([
    'a loopback address' => ['https://127.0.0.1/client.json'],
    'a short IPv4 form' => ['https://127.1/client.json'],
    'the IPv6 loopback' => ['https://[::1]:8444/client.json'],
    'an IPv4-mapped loopback' => ['https://[::ffff:127.0.0.1]/client.json'],
]);

it('refuses localhost when the name server gives it a loopback address', function (): void {
    withNameServer([
        'localhost 1' => ['records' => [['localhost', 1, '127.0.0.1']]],
        'localhost 28' => ['records' => [['localhost', 28, '::1']]],
    ], function (NameResolver $names): void {
        expect(fn (): string => MetadataAddress::checked('https://localhost:8444/client.json', $names, Deadline::in(2000)))
            ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: the host of the metadata URL has an internal address.');
    });
});

it('refuses a metadata URL without a host', function (): void {
    expect(fn (): string => MetadataAddress::checked('client.json', noNameServer(), Deadline::in(5000)))
        ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: the host of the metadata URL has no address.');
});
