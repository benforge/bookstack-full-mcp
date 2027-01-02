<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\DnsQuery;
use BookStackFullMcp\OAuth\DnsReader;
use BookStackFullMcp\OAuth\InvalidClientMetadata;
use BookStackFullMcp\Tests\Unit\OAuth\DnsResponder;

/*
 * The module reads each answer of a name server with bounds on each read.
 * These tests give it answers byte by byte.
 */

function dnsInvalid(): string
{
    return 'Invalid client metadata: the name server gives an invalid answer for the host of the metadata URL.';
}

/**
 * An answer to the query of host.example.test for the type, with this ID
 * and these flags, the answer count and the bytes after the question.
 */
function dnsAnswer(int $type, string $records, int $count = 1, int $flags = 0x8180, int $id = 0x1234, string $name = 'host.example.test', int $dnsClass = 1): DnsReader
{
    return new DnsReader(pack('n6', $id, $flags, 1, $count, 0, 0) . DnsResponder::name($name) . pack('nn', $type, $dnsClass) . $records);
}

/**
 * A record whose owner is a pointer to the name of the question.
 */
function dnsRecord(int $type, string $data, int $dnsClass = 1): string
{
    return "\xC0\x0C" . pack('nnNn', $type, $dnsClass, 60, strlen($data)) . $data;
}

function hostQuery(int $type = 1): DnsQuery
{
    return new DnsQuery('host.example.test', $type, 0x1234);
}

it('asks one question with recursion for the name and the type', function (): void {
    expect(bin2hex((new DnsQuery('Host.example.test', 28, 0xBEEF))->packet()))
        ->toBe('beef01000001000000000000' . bin2hex(DnsResponder::name('Host.example.test')) . '001c0001');
});

it('gives the addresses of the asked type for the name of the question', function (): void {
    $records = dnsRecord(1, (string) inet_pton('93.184.215.14'))
        . dnsRecord(28, (string) inet_pton('2606:4700:4700::1111'))
        . dnsRecord(1, (string) inet_pton('192.0.2.1'), dnsClass: 3)
        . dnsRecord(16, 'text')
        . dnsRecord(1, (string) inet_pton('8.8.8.8'));

    expect(hostQuery()->answer(dnsAnswer(1, $records, 5)))->toBe(['93.184.215.14', '8.8.8.8'])
        ->and(hostQuery(28)->answer(dnsAnswer(28, $records, 5)))->toBe(['2606:4700:4700::1111']);
});

it('compares the names without case', function (): void {
    expect(hostQuery()->answer(dnsAnswer(1, dnsRecord(1, "\x5d\xb8\xd7\x0e"), name: 'HOST.Example.TEST')))->toBe(['93.184.215.14']);
});

it('gives no address for NXDOMAIN, and null when the server fails or refuses', function (int $rcode, ?array $addresses): void {
    expect(hostQuery()->answer(dnsAnswer(1, '', 0, 0x8180 | $rcode)))->toBe($addresses);
})->with([
    'NOERROR' => [0, []],
    'NXDOMAIN' => [3, []],
    'SERVFAIL' => [2, null],
    'REFUSED' => [5, null],
]);

it('reads a CNAME target with a pointer to an earlier name', function (): void {
    // The target is "edge" and a pointer to "example.test" in the question.
    $alias = "\xC0\x0C" . pack('nnNn', 5, 1, 60, 7) . "\x04edge\xC0\x11";
    $edge = "\x04edge\xC0\x11" . pack('nnNn', 1, 1, 60, 4) . "\x5d\xb8\xd7\x0e";

    expect(hostQuery()->answer(dnsAnswer(1, $alias . $edge, 2)))->toBe(['93.184.215.14']);
});

it('refuses an answer that is not a valid answer to the query', function (int $flags, string $name, int $type, int $dnsClass, int $count): void {
    $reply = new DnsReader(pack('n6', 0x1234, $flags, $count, 0, 0, 0) . DnsResponder::name($name) . pack('nn', $type, $dnsClass));

    expect(fn (): ?array => hostQuery()->answer($reply))->toThrow(InvalidClientMetadata::class, dnsInvalid());
})->with([
    'a query, not a response' => [0x0180, 'host.example.test', 1, 1, 1],
    'another name' => [0x8180, 'other.example.test', 1, 1, 1],
    'another type' => [0x8180, 'host.example.test', 28, 1, 1],
    'another class' => [0x8180, 'host.example.test', 1, 3, 1],
    'two questions' => [0x8180, 'host.example.test', 1, 1, 2],
    'no question' => [0x8180, 'host.example.test', 1, 1, 0],
    'another response code' => [0x8184, 'host.example.test', 1, 1, 1],
]);

it('refuses a truncated answer', function (): void {
    expect(fn (): ?array => hostQuery()->answer(dnsAnswer(1, dnsRecord(1, "\x5d\xb8\xd7\x0e"), flags: 0x8380)))
        ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: the name server gives a truncated answer for the host of the metadata URL.');
});

it('refuses an address of the wrong size', function (int $type, string $data): void {
    expect(fn (): ?array => hostQuery($type)->answer(dnsAnswer($type, dnsRecord($type, $data))))->toThrow(InvalidClientMetadata::class, dnsInvalid());
})->with([
    'A with 16 bytes' => [1, (string) inet_pton('2606:4700:4700::1111')],
    'A with 3 bytes' => [1, "\x5d\xb8\xd7"],
    'AAAA with 4 bytes' => [28, "\x5d\xb8\xd7\x0e"],
]);

it('refuses a CNAME target that goes past the data of its record', function (): void {
    $alias = "\xC0\x0C" . pack('nnNn', 5, 1, 60, 2) . "\x04edge\xC0\x11";

    expect(fn (): ?array => hostQuery()->answer(dnsAnswer(1, $alias)))->toThrow(InvalidClientMetadata::class, dnsInvalid());
});

it('refuses a read past the end of the message', function (string $records, int $count): void {
    expect(fn (): ?array => hostQuery()->answer(dnsAnswer(1, $records, $count)))->toThrow(InvalidClientMetadata::class, dnsInvalid());
})->with([
    'more records than the message has' => [dnsRecord(1, "\x5d\xb8\xd7\x0e"), 2],
    'a cut record head' => ["\xC0\x0C" . pack('nnN', 1, 1, 60), 1],
    'cut record data' => ["\xC0\x0C" . pack('nnNn', 1, 1, 60, 4) . "\x5d\xb8", 1],
    'a cut pointer' => ["\xC0", 1],
    'a cut label' => ["\x09host", 1],
    'a name without its end' => ["\x04host", 1],
]);

it('refuses a header or a question past the end of the message', function (string $message): void {
    expect(fn (): ?array => hostQuery()->answer(new DnsReader($message)))->toThrow(InvalidClientMetadata::class, dnsInvalid());
})->with([
    'a cut header' => [pack('n3', 0x1234, 0x8180, 1)],
    'a cut question' => [pack('n6', 0x1234, 0x8180, 1, 0, 0, 0) . DnsResponder::name('host.example.test') . "\x00"],
]);

it('refuses a pointer that does not point back, and a pointer loop', function (string $records): void {
    expect(fn (): ?array => hostQuery()->answer(dnsAnswer(1, $records)))->toThrow(InvalidClientMetadata::class, dnsInvalid());
})->with([
    // The question ends at offset 35, so the first record starts at offset 35.
    'a pointer to itself' => ["\xC0\x23" . pack('nnNn', 1, 1, 60, 4) . "\x5d\xb8\xd7\x0e"],
    'a pointer forward' => ["\xC0\x30" . pack('nnNn', 1, 1, 60, 4) . "\x5d\xb8\xd7\x0e"],
    'a loop of two pointers' => ["\x01a\xC0\x23"],
    'a reserved label type' => ["\x40" . pack('nnNn', 1, 1, 60, 4) . "\x5d\xb8\xd7\x0e"],
    'a reserved label type 0x80' => ["\x80" . pack('nnNn', 1, 1, 60, 4) . "\x5d\xb8\xd7\x0e"],
]);

/**
 * A message whose first record name is a chain of pointers: each pointer
 * points to the one before it, and the first to the name of the question.
 * The record starts at offset 35, after the question.
 */
function pointerChain(int $pointers): DnsReader
{
    $chain = "\xC0\x0C";

    for ($index = 1; $index < $pointers; $index++) {
        $chain .= pack('n', 0xC000 | (35 + 2 * ($index - 1)));
    }

    return dnsAnswer(1, $chain);
}

it('follows 16 pointers in one name', function (): void {
    expect(pointerChain(16)->name(35 + 2 * 15))->toBe(['host.example.test', 35 + 2 * 16]);
});

it('refuses a name with more than 16 pointers', function (): void {
    expect(fn (): array => pointerChain(17)->name(35 + 2 * 16))->toThrow(InvalidClientMetadata::class, dnsInvalid());
});
