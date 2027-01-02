<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\InternalAddress;

/*
 * The module reads a client metadata document from an origin that the
 * administrator did not list only when no address of its host is internal.
 * Each range gives its first and its last address. The public addresses next
 * to each range show its bounds.
 */

it('finds an internal IPv4 address in each internal range', function (string $address): void {
    expect(InternalAddress::includes($address))->toBeTrue();
})->with([
    'unspecified, first' => ['0.0.0.0'],
    'unspecified, last' => ['0.255.255.255'],
    'private 10/8, first' => ['10.0.0.0'],
    'private 10/8, last' => ['10.255.255.255'],
    'shared, first' => ['100.64.0.0'],
    'shared, last' => ['100.127.255.255'],
    'loopback, first' => ['127.0.0.0'],
    'loopback' => ['127.0.0.1'],
    'loopback, last' => ['127.255.255.255'],
    'link local, first' => ['169.254.0.0'],
    'link local, cloud metadata' => ['169.254.169.254'],
    'link local, last' => ['169.254.255.255'],
    'private 172.16/12, first' => ['172.16.0.0'],
    'private 172.16/12, last' => ['172.31.255.255'],
    'reserved IETF protocol assignments, first' => ['192.0.0.0'],
    'reserved IETF protocol assignments, last' => ['192.0.0.255'],
    'documentation 192.0.2/24, first' => ['192.0.2.0'],
    'documentation 192.0.2/24, last' => ['192.0.2.255'],
    'reserved 6to4 relay anycast, first' => ['192.88.99.0'],
    'reserved 6to4 relay anycast, last' => ['192.88.99.255'],
    'private 192.168/16, first' => ['192.168.0.0'],
    'private 192.168/16, last' => ['192.168.255.255'],
    'reserved benchmarking, first' => ['198.18.0.0'],
    'reserved benchmarking, last' => ['198.19.255.255'],
    'documentation 198.51.100/24, first' => ['198.51.100.0'],
    'documentation 198.51.100/24, last' => ['198.51.100.255'],
    'documentation 203.0.113/24, first' => ['203.0.113.0'],
    'documentation 203.0.113/24, last' => ['203.0.113.255'],
    'multicast, first' => ['224.0.0.0'],
    'multicast, last' => ['239.255.255.255'],
    'reserved 240/4, first' => ['240.0.0.0'],
    'reserved 240/4, before broadcast' => ['255.255.255.254'],
    'broadcast' => ['255.255.255.255'],
]);

it('admits a public IPv4 address, also next to each internal range', function (string $address): void {
    expect(InternalAddress::includes($address))->toBeFalse();
})->with([
    'after unspecified' => ['1.0.0.0'],
    'before private 10/8' => ['9.255.255.255'],
    'after private 10/8' => ['11.0.0.0'],
    'a public resolver' => ['8.8.8.8'],
    'before shared' => ['100.63.255.255'],
    'after shared' => ['100.128.0.0'],
    'before loopback' => ['126.255.255.255'],
    'after loopback' => ['128.0.0.0'],
    'before link local' => ['169.253.255.255'],
    'after link local' => ['169.255.0.0'],
    'before private 172.16/12' => ['172.15.255.255'],
    'after private 172.16/12' => ['172.32.0.0'],
    'before reserved IETF protocol assignments' => ['191.255.255.255'],
    'between reserved IETF protocol assignments and documentation' => ['192.0.1.0'],
    'after documentation 192.0.2/24' => ['192.0.3.0'],
    'before reserved 6to4 relay anycast' => ['192.88.98.255'],
    'after reserved 6to4 relay anycast' => ['192.88.100.0'],
    'before private 192.168/16' => ['192.167.255.255'],
    'after private 192.168/16' => ['192.169.0.0'],
    'before reserved benchmarking' => ['198.17.255.255'],
    'after reserved benchmarking' => ['198.20.0.0'],
    'before documentation 198.51.100/24' => ['198.51.99.255'],
    'after documentation 198.51.100/24' => ['198.51.101.0'],
    'before documentation 203.0.113/24' => ['203.0.112.255'],
    'after documentation 203.0.113/24' => ['203.0.114.0'],
    'before multicast' => ['223.255.255.255'],
]);

it('finds an internal IPv6 address in each internal range', function (string $address): void {
    expect(InternalAddress::includes($address))->toBeTrue();
})->with([
    'unspecified' => ['::'],
    'loopback' => ['::1'],
    'reserved, next to loopback' => ['::2'],
    'IPv4-compatible loopback' => ['::127.0.0.1'],
    'IPv4-mapped loopback' => ['::ffff:127.0.0.1'],
    'IPv4-mapped private' => ['::ffff:10.1.2.3'],
    'IPv4-mapped cloud metadata' => ['::ffff:169.254.169.254'],
    'IPv4-mapped unspecified' => ['::ffff:0.0.0.0'],
    'IPv4-mapped broadcast' => ['::ffff:255.255.255.255'],
    'before IPv4-mapped' => ['::fffe:808:808'],
    'after IPv4-mapped' => ['::1:ffff:808:808'],
    'NAT64 loopback' => ['64:ff9b::127.0.0.1'],
    'NAT64 private' => ['64:ff9b::192.168.1.1'],
    'NAT64 cloud metadata' => ['64:ff9b::a9fe:a9fe'],
    'after NAT64' => ['64:ff9b::1:808:808'],
    'local-use NAT64' => ['64:ff9b:1::808:808'],
    'discard only' => ['100::1'],
    'before global unicast' => ['1fff:ffff:ffff:ffff:ffff:ffff:ffff:ffff'],
    'reserved IETF protocol assignments, first' => ['2001::'],
    'Teredo' => ['2001:0:4136:e378:8000:63bf:3fff:fdd2'],
    'reserved IETF protocol assignments, last' => ['2001:1ff:ffff:ffff:ffff:ffff:ffff:ffff'],
    'documentation 2001:db8::/32, first' => ['2001:db8::'],
    'documentation 2001:db8::/32, last' => ['2001:db8:ffff:ffff:ffff:ffff:ffff:ffff'],
    '6to4 loopback' => ['2002:7f00:1::'],
    '6to4 private' => ['2002:c0a8:101::1'],
    '6to4 cloud metadata' => ['2002:a9fe:a9fe::'],
    'documentation 3fff::/20, first' => ['3fff::'],
    'documentation 3fff::/20, last' => ['3fff:fff:ffff:ffff:ffff:ffff:ffff:ffff'],
    'after global unicast' => ['4000::'],
    'unique local, first' => ['fc00::'],
    'unique local, last' => ['fdff:ffff:ffff:ffff:ffff:ffff:ffff:ffff'],
    'link local, first' => ['fe80::'],
    'link local' => ['fe80::1'],
    'link local, last' => ['febf:ffff:ffff:ffff:ffff:ffff:ffff:ffff'],
    'deprecated site local' => ['fec0::1'],
    'multicast, first' => ['ff00::'],
    'multicast, all nodes' => ['ff02::1'],
    'multicast, last' => ['ffff:ffff:ffff:ffff:ffff:ffff:ffff:ffff'],
]);

it('admits a public IPv6 address, also next to each internal range', function (string $address): void {
    expect(InternalAddress::includes($address))->toBeFalse();
})->with([
    'global unicast, first' => ['2000::'],
    'after reserved IETF protocol assignments' => ['2001:200::'],
    'before documentation 2001:db8::/32' => ['2001:db7:ffff:ffff:ffff:ffff:ffff:ffff'],
    'after documentation 2001:db8::/32' => ['2001:db9::'],
    'a public resolver' => ['2001:4860:4860::8888'],
    'before 6to4' => ['2001:ffff:ffff:ffff:ffff:ffff:ffff:ffff'],
    '6to4 public' => ['2002:808:808::'],
    'after 6to4' => ['2003::'],
    'another public resolver' => ['2606:4700:4700::1111'],
    'before documentation 3fff::/20' => ['3ffe:ffff:ffff:ffff:ffff:ffff:ffff:ffff'],
    'after documentation 3fff::/20' => ['3fff:1000::'],
    'global unicast, last' => ['3fff:ffff:ffff:ffff:ffff:ffff:ffff:ffff'],
    'IPv4-mapped public' => ['::ffff:8.8.8.8'],
    'IPv4-mapped public, above 128.0.0.0' => ['::ffff:198.20.0.1'],
    'NAT64 public' => ['64:ff9b::8.8.8.8'],
    'NAT64 public, above 128.0.0.0' => ['64:ff9b::203.0.114.1'],
]);

it('counts a value that is not an IP address as internal', function (string $value): void {
    expect(InternalAddress::includes($value))->toBeTrue();
})->with([
    'a host name' => ['localhost'],
    'an address in brackets' => ['[2606:4700:4700::1111]'],
    'empty' => [''],
]);
