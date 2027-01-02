<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\Deadline;
use BookStackFullMcp\OAuth\InvalidClientMetadata;
use BookStackFullMcp\OAuth\NameResolver;
use BookStackFullMcp\Tests\Unit\OAuth\DnsServer;

/*
 * The module asks the name servers for the A and AAAA records of a host
 * name itself, on UDP, within one deadline. Each test uses real DNS servers
 * on the loopback interface (DnsServer), with the answers that it chose.
 */

/**
 * Starts one DNS server for each list of answers, runs the check with them,
 * and stops them.
 *
 * @param list<array<string, array<string, mixed>>> $answers
 * @param Closure(list<DnsServer>): void $check
 */
function withDnsServers(array $answers, Closure $check): void
{
    $servers = [];

    try {
        foreach ($answers as $serverAnswers) {
            $servers[] = DnsServer::start($serverAnswers);
        }

        $check($servers);
    } finally {
        foreach ($servers as $server) {
            $server->stop();
        }
    }
}

/**
 * The addresses of a name from these servers, within a deadline.
 *
 * @param list<DnsServer> $servers
 *
 * @return list<string>
 */
function addressesFrom(array $servers, string $name, int $milliseconds = 2000): array
{
    $endpoints = array_map(static fn (DnsServer $server): string => $server->endpoint, $servers);

    return (new NameResolver($endpoints))->addresses($name, Deadline::in($milliseconds));
}

function dnsRefusal(string $reason): string
{
    return 'Invalid client metadata: ' . $reason . '.';
}

it('gives the addresses of both families, and sends the A and AAAA queries together', function (): void {
    withDnsServers([[
        'dual.example.test 1' => ['records' => [['dual.example.test', 1, '93.184.215.14'], ['dual.example.test', 1, '8.8.8.8']], 'delay' => 300],
        'dual.example.test 28' => ['records' => [['dual.example.test', 28, '2606:4700:4700::1111']], 'delay' => 300],
    ]], function (array $servers): void {
        $started = microtime(true);

        expect(addressesFrom($servers, 'dual.example.test'))->toBe(['93.184.215.14', '8.8.8.8', '2606:4700:4700::1111'])
            ->and(microtime(true) - $started)->toBeLessThan(0.55)
            ->and($servers[0]->queries())->toBe(['dual.example.test 1', 'dual.example.test 28']);
    });
});

it('gives the IPv6 addresses of a name that has no IPv4 address', function (): void {
    withDnsServers([[
        'v6.example.test 1' => ['records' => []],
        'v6.example.test 28' => ['records' => [['v6.example.test', 28, '2606:4700:4700::1111']]],
    ]], function (array $servers): void {
        expect(addressesFrom($servers, 'v6.example.test'))->toBe(['2606:4700:4700::1111']);
    });
});

it('gives no address for a name that does not exist, or that has no record of either type', function (string $name): void {
    withDnsServers([[
        'empty.example.test 1' => ['records' => []],
        'empty.example.test 28' => ['records' => []],
    ]], function (array $servers) use ($name): void {
        expect(addressesFrom($servers, $name))->toBe([]);
    });
})->with(['NXDOMAIN' => ['none.example.test'], 'NOERROR without a record' => ['empty.example.test']]);

it('asks the name server of the system for a name', function (): void {
    expect(fn (): array => (new NameResolver())->addresses('no-client.invalid', Deadline::in(2000)))->not->toThrow(InvalidClientMetadata::class);
});

it('follows the CNAME chain of the name, and keeps only the addresses of its last name', function (): void {
    $chain = [
        ['www.example.test', 5, 'Edge.Example.Test'],
        ['other.example.test', 1, '1.1.1.1'],
        ['edge.example.test', 5, 'last.example.test'],
        // A copy of a record is the same data (RFC 2181, section 5).
        ['Edge.example.test', 5, 'LAST.example.test'],
        ['LAST.example.test', 1, '93.184.215.14'],
        ['last.example.test', 28, '2606:4700:4700::1111'],
    ];
    withDnsServers([[
        'www.example.test 1' => ['records' => $chain],
        'www.example.test 28' => ['records' => $chain],
    ]], function (array $servers): void {
        expect(addressesFrom($servers, 'www.example.test'))->toBe(['93.184.215.14', '2606:4700:4700::1111']);
    });
});

it('refuses a name with a CNAME and other data, or with two CNAME targets (RFC 2181, section 10.1)', function (array $records): void {
    $records[] = ['edge.example.test', 1, '93.184.215.14'];
    $records[] = ['other.example.test', 1, '1.1.1.1'];
    withDnsServers([[
        'www.example.test 1' => ['records' => $records],
        'www.example.test 28' => ['records' => []],
    ]], function (array $servers): void {
        expect(fn (): array => addressesFrom($servers, 'www.example.test'))
            ->toThrow(InvalidClientMetadata::class, dnsRefusal('the name server gives an invalid answer for the host of the metadata URL'));
    });
})->with([
    'a CNAME, then an A record' => [[['www.example.test', 5, 'edge.example.test'], ['www.example.test', 1, '9.9.9.9']]],
    'an A record, then a CNAME' => [[['www.example.test', 1, '9.9.9.9'], ['www.example.test', 5, 'edge.example.test']]],
    'a CNAME, then an AAAA record' => [[['www.example.test', 5, 'edge.example.test'], ['WWW.example.test', 28, '2001:db8::9']]],
    'an AAAA record, then a CNAME' => [[['www.example.test', 28, '2001:db8::9'], ['www.example.test', 5, 'edge.example.test']]],
    'two CNAME targets' => [[['www.example.test', 5, 'edge.example.test'], ['www.example.test', 5, 'other.example.test']]],
    'two CNAME targets, in the other order' => [[['www.example.test', 5, 'other.example.test'], ['www.example.test', 5, 'edge.example.test']]],
    'a CNAME and an A record on the next name of the chain' => [[['www.example.test', 5, 'edge.example.test'], ['edge.example.test', 5, 'other.example.test']]],
]);

/**
 * A chain of CNAME records from c0.example.test to the name c<links>, which
 * has one address.
 *
 * @return array<string, array<string, mixed>>
 */
function cnameChain(int $links): array
{
    $records = [["c{$links}.example.test", 1, '93.184.215.14']];

    for ($link = 0; $link < $links; $link++) {
        $records[] = ["c{$link}.example.test", 5, 'c' . ($link + 1) . '.example.test'];
    }

    return ['c0.example.test 1' => ['records' => $records], 'c0.example.test 28' => ['records' => []]];
}

it('follows a CNAME chain of 8 links', function (): void {
    withDnsServers([cnameChain(8)], function (array $servers): void {
        expect(addressesFrom($servers, 'c0.example.test'))->toBe(['93.184.215.14']);
    });
});

it('refuses a CNAME chain of more than 8 links', function (): void {
    withDnsServers([cnameChain(9)], function (array $servers): void {
        expect(fn (): array => addressesFrom($servers, 'c0.example.test'))
            ->toThrow(InvalidClientMetadata::class, dnsRefusal('the host of the metadata URL has a CNAME chain of more than 8 links'));
    });
});

it('refuses a CNAME loop', function (): void {
    $loop = [['c0.example.test', 5, 'c1.example.test'], ['c1.example.test', 5, 'c0.example.test']];
    withDnsServers([['c0.example.test 1' => ['records' => $loop]]], function (array $servers): void {
        expect(fn (): array => addressesFrom($servers, 'c0.example.test'))
            ->toThrow(InvalidClientMetadata::class, dnsRefusal('the host of the metadata URL has a CNAME chain of more than 8 links'));
    });
});

it('asks the next name server for the type that a server fails or refuses, and only for it', function (int $rcode): void {
    withDnsServers([
        ['mixed.example.test 1' => ['records' => [['mixed.example.test', 1, '93.184.215.14']]], 'mixed.example.test 28' => ['rcode' => $rcode]],
        ['mixed.example.test 1' => ['records' => [['mixed.example.test', 1, '1.1.1.1']]], 'mixed.example.test 28' => ['records' => [['mixed.example.test', 28, '2606:4700:4700::1111']]]],
    ], function (array $servers): void {
        expect(addressesFrom($servers, 'mixed.example.test'))->toBe(['93.184.215.14', '2606:4700:4700::1111'])
            ->and($servers[1]->queries())->toBe(['mixed.example.test 28']);
    });
})->with(['SERVFAIL' => [2], 'REFUSED' => [5]]);

it('refuses the name when the last name server fails', function (): void {
    withDnsServers([['bad.example.test 1' => ['rcode' => 2], 'bad.example.test 28' => ['rcode' => 5]]], function (array $servers): void {
        $started = microtime(true);

        expect(fn (): array => addressesFrom($servers, 'bad.example.test'))
            ->toThrow(InvalidClientMetadata::class, dnsRefusal('the name servers give no answer for the host of the metadata URL'));
        expect(microtime(true) - $started)->toBeLessThan(1.0);
    });
});

it('gives each name server an equal part of the time that remains', function (): void {
    withDnsServers([
        ['slow.example.test 1' => ['silent' => true], 'slow.example.test 28' => ['silent' => true]],
        ['slow.example.test 1' => ['records' => [['slow.example.test', 1, '93.184.215.14']]], 'slow.example.test 28' => ['records' => []]],
    ], function (array $servers): void {
        $started = microtime(true);

        expect(addressesFrom($servers, 'slow.example.test', 1600))->toBe(['93.184.215.14'])
            ->and(microtime(true) - $started)->toBeGreaterThan(0.75)->toBeLessThan(1.1)
            ->and($servers[1]->queries())->toBe(['slow.example.test 1', 'slow.example.test 28']);
    });
});

it('refuses the name when no name server answers before the deadline', function (): void {
    withDnsServers([
        ['slow.example.test 1' => ['silent' => true], 'slow.example.test 28' => ['silent' => true]],
        ['slow.example.test 1' => ['delay' => 2000], 'slow.example.test 28' => ['delay' => 2000]],
    ], function (array $servers): void {
        $started = microtime(true);

        expect(fn (): array => addressesFrom($servers, 'slow.example.test', 800))
            ->toThrow(InvalidClientMetadata::class, dnsRefusal('the name resolution of the metadata URL takes longer than the response timeout'));
        expect(microtime(true) - $started)->toBeGreaterThan(0.79)->toBeLessThan(1.0);
    });
});

it('sends no query when no time remains', function (int $count): void {
    withDnsServers(array_fill(0, $count, ['late.example.test 1' => ['silent' => true], 'late.example.test 28' => ['silent' => true]]), function (array $servers): void {
        $started = microtime(true);

        expect(fn (): array => addressesFrom($servers, 'late.example.test', 0))
            ->toThrow(InvalidClientMetadata::class, dnsRefusal('the name resolution of the metadata URL takes longer than the response timeout'));
        expect(microtime(true) - $started)->toBeLessThan(0.05);
        // The time for a query on the loopback interface to arrive.
        usleep(100_000);

        foreach ($servers as $server) {
            expect($server->queries())->toBe([]);
        }
    });
})->with(['one name server' => [1], 'two name servers' => [2]]);

/**
 * Runs the check with the error handler of Laravel, which turns a warning
 * of PHP into an exception, as in BookStack.
 */
function withLaravelErrors(Closure $check): void
{
    set_error_handler(static function (int $level, string $message, string $file, int $line): never {
        throw new ErrorException($message, 0, $level, $file, $line);
    });

    try {
        $check();
    } finally {
        restore_error_handler();
    }
}

it('asks the next name server at once when a server cannot be used', function (string $unusable): void {
    withDnsServers([['up.example.test 1' => ['records' => [['up.example.test', 1, '93.184.215.14']]], 'up.example.test 28' => ['records' => []]]], function (array $servers) use ($unusable): void {
        withLaravelErrors(function () use ($servers, $unusable): void {
            $started = microtime(true);

            expect((new NameResolver([$unusable, $servers[0]->endpoint]))->addresses('up.example.test', Deadline::in(2000)))->toBe(['93.184.215.14'])
                ->and(microtime(true) - $started)->toBeLessThan(0.5);
        });
    });
})->with([
    'a closed port' => [closedUdpPort()],
    'an address that the system cannot connect to' => ['[fe80::1]:53'],
]);

function closedUdpPort(): string
{
    $closed = stream_socket_server('udp://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND);
    $endpoint = $closed === false ? false : stream_socket_get_name($closed, false);
    assert($closed !== false && is_string($endpoint));
    fclose($closed);

    return $endpoint;
}

it('asks a name server on an IPv6 address', function (): void {
    $server = DnsServer::start(['six.example.test 1' => ['records' => []], 'six.example.test 28' => ['records' => [['six.example.test', 28, '2606:4700:4700::1111']]]], '[::1]:0');

    try {
        expect($server->endpoint)->toStartWith('[::1]:')
            ->and((new NameResolver([$server->endpoint]))->addresses('six.example.test', Deadline::in(2000)))->toBe(['2606:4700:4700::1111']);
    } finally {
        $server->stop();
    }
});

it('refuses a name without a name server', function (): void {
    expect(fn (): array => (new NameResolver([]))->addresses('host.example.test', Deadline::in(2000)))
        ->toThrow(InvalidClientMetadata::class, dnsRefusal('the module has no name server to resolve the host of the metadata URL'));
});

it('refuses a truncated answer, without a TCP query', function (): void {
    withDnsServers([['big.example.test 1' => ['records' => [['big.example.test', 1, '93.184.215.14']], 'truncated' => true]]], function (array $servers): void {
        expect(fn (): array => addressesFrom($servers, 'big.example.test'))
            ->toThrow(InvalidClientMetadata::class, dnsRefusal('the name server gives a truncated answer for the host of the metadata URL'));
    });
});

it('refuses an answer that a name server gives with another response code', function (): void {
    withDnsServers([['odd.example.test 1' => ['rcode' => 1], 'odd.example.test 28' => ['records' => []]]], function (array $servers): void {
        expect(fn (): array => addressesFrom($servers, 'odd.example.test'))
            ->toThrow(InvalidClientMetadata::class, dnsRefusal('the name server gives an invalid answer for the host of the metadata URL'));
    });
});

it('refuses an answer whose record goes past the end of the message', function (): void {
    // One A record whose data length says 4 bytes, but that has 2.
    $record = bin2hex("\xC0\x0C" . pack('nnNn', 1, 1, 60, 4)) . '5db8';
    withDnsServers([['cut.example.test 1' => ['raw' => $record, 'count' => 1], 'cut.example.test 28' => ['records' => []]]], function (array $servers): void {
        expect(fn (): array => addressesFrom($servers, 'cut.example.test'))
            ->toThrow(InvalidClientMetadata::class, dnsRefusal('the name server gives an invalid answer for the host of the metadata URL'));
    });
});

/**
 * The answer of size.example.test to a query of the asked type: one record
 * of this type with its address, then one record of the other type with
 * this number of bytes.
 *
 * @return array<string, array<string, mixed>>
 */
function sizedAnswer(int $asked, int $other, int $size): array
{
    $address = $asked === 1 ? "\x5d\xb8\xd7\x0e" : (string) inet_pton('2606:4700:4700::1111');
    $record = static fn (int $type, string $data): string => "\xC0\x0C" . pack('nnNn', $type, 1, 60, strlen($data)) . $data;

    return [
        'size.example.test ' . $asked => ['raw' => bin2hex($record($asked, $address) . $record($other, str_repeat("\x01", $size))), 'count' => 2],
        'size.example.test ' . $other => ['records' => []],
    ];
}

it('keeps only the addresses of the asked type when each A and AAAA record has its size', function (int $asked, int $other, int $size, string $address): void {
    withDnsServers([sizedAnswer($asked, $other, $size)], function (array $servers) use ($address): void {
        expect(addressesFrom($servers, 'size.example.test'))->toBe([$address]);
    });
})->with([
    'an AAAA record of 16 bytes in the answer to an A query' => [1, 28, 16, '93.184.215.14'],
    'an A record of 4 bytes in the answer to an AAAA query' => [28, 1, 4, '2606:4700:4700::1111'],
]);

it('refuses an A or AAAA record of the wrong size in the answer section, also when it has the other type', function (int $asked, int $other, int $size): void {
    withDnsServers([sizedAnswer($asked, $other, $size)], function (array $servers): void {
        expect(fn (): array => addressesFrom($servers, 'size.example.test'))
            ->toThrow(InvalidClientMetadata::class, dnsRefusal('the name server gives an invalid answer for the host of the metadata URL'));
    });
})->with([
    'an AAAA record of 4 bytes in the answer to an A query' => [1, 28, 4],
    'an AAAA record of 0 bytes in the answer to an A query' => [1, 28, 0],
    'an AAAA record of 15 bytes in the answer to an A query' => [1, 28, 15],
    'an AAAA record of 17 bytes in the answer to an A query' => [1, 28, 17],
    'an A record of 16 bytes in the answer to an AAAA query' => [28, 1, 16],
    'an A record of 3 bytes in the answer to an AAAA query' => [28, 1, 3],
    'an A record of 5 bytes in the answer to an AAAA query' => [28, 1, 5],
]);

it('refuses an answer whose ID is the ID of no query', function (): void {
    withDnsServers([[
        'stray.example.test 1' => ['records' => [['stray.example.test', 1, '93.184.215.14']], 'strangerId' => true],
        'stray.example.test 28' => ['records' => []],
    ]], function (array $servers): void {
        expect(fn (): array => addressesFrom($servers, 'stray.example.test'))
            ->toThrow(InvalidClientMetadata::class, dnsRefusal('the name server gives an invalid answer for the host of the metadata URL'));
    });
});

it('reads the authority and additional sections to their end, and never uses their addresses', function (): void {
    $answer = static fn (int $type, string $address): array => [
        'records' => [['host.example.test', $type, $address]],
        'authority' => [['example.test', 2, 'ns.example.test']],
        'additional' => [['ns.example.test', 1, '192.0.2.53'], ['host.example.test', 1, '6.6.6.6'], ['host.example.test', 28, '2001:db8::6']],
    ];
    withDnsServers([[
        'host.example.test 1' => $answer(1, '93.184.215.14'),
        'host.example.test 28' => $answer(28, '2606:4700:4700::1111'),
    ]], function (array $servers): void {
        expect(addressesFrom($servers, 'host.example.test'))->toBe(['93.184.215.14', '2606:4700:4700::1111']);
    });
});

it('refuses an answer whose authority or additional section has fewer records than its count', function (string $section, string $count, int $records): void {
    $answer = [
        'records' => [['host.example.test', 1, '93.184.215.14']],
        $section => array_fill(0, $records, ['example.test', 2, 'ns.example.test']),
        $count => $records + 1,
    ];
    withDnsServers([['host.example.test 1' => $answer, 'host.example.test 28' => ['records' => []]]], function (array $servers): void {
        expect(fn (): array => addressesFrom($servers, 'host.example.test'))
            ->toThrow(InvalidClientMetadata::class, dnsRefusal('the name server gives an invalid answer for the host of the metadata URL'));
    });
})->with([
    'an empty authority section that counts one record' => ['authority', 'nscount', 0],
    'an empty additional section that counts one record' => ['additional', 'arcount', 0],
    'an authority section with one record of two' => ['authority', 'nscount', 1],
    'an additional section with one record of two' => ['additional', 'arcount', 1],
]);

it('refuses an answer with an additional record past the end of the message, or with bytes after its last record', function (string $after, int $additional): void {
    $record = bin2hex("\xC0\x0C" . pack('nnNn', 1, 1, 60, 4) . "\x5d\xb8\xd7\x0e");
    withDnsServers([['cut.example.test 1' => ['raw' => $record . $after, 'count' => 1, 'arcount' => $additional], 'cut.example.test 28' => ['records' => []]]], function (array $servers): void {
        expect(fn (): array => addressesFrom($servers, 'cut.example.test'))
            ->toThrow(InvalidClientMetadata::class, dnsRefusal('the name server gives an invalid answer for the host of the metadata URL'));
    });
})->with([
    // An additional A record whose data length says 4 bytes, but that has 2.
    'a cut additional record' => [bin2hex("\xC0\x0C" . pack('nnNn', 1, 1, 60, 4)) . '5db8', 1],
    'a byte after the last record' => ['00', 0],
]);

it('reads the name servers of a resolv.conf file in its order, and ignores an entry that it cannot read', function (): void {
    $file = sys_get_temp_dir() . '/bsfm-resolv-' . bin2hex(random_bytes(8));
    file_put_contents($file, implode("\n", [
        '# nameserver 192.0.2.1',
        'nameserver 127.0.0.53',
        'search example.test',
        'nameserver   2001:db8::53   ',
        "nameserver\t192.0.2.53",
        'nameserver fe80::1%eth0',
        'nameserver example.test',
        'nameserver',
        ' nameserver 192.0.2.54',
        'nameservers 192.0.2.55',
        'options edns0',
    ]));

    try {
        expect(NameResolver::servers($file))->toBe(['127.0.0.53:53', '[2001:db8::53]:53', '192.0.2.53:53']);
    } finally {
        unlink($file);
    }
});

it('has no name server when the resolv.conf file cannot be read', function (): void {
    expect(NameResolver::servers(sys_get_temp_dir() . '/bsfm-no-resolv-' . bin2hex(random_bytes(8))))->toBe([]);
});
