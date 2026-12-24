<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\RedirectUriMatcher;

it('accepts a redirect URI that is registered exactly, for a native client and for another client', function (bool $native): void {
    expect(RedirectUriMatcher::matches('https://client.example.test/callback', ['https://client.example.test/callback'], $native))->toBeTrue();
})->with(['a native client' => [true], 'a web client' => [false]]);

it('accepts any port on a loopback redirect URI of a native client when the rest is exact', function (string $requested, string $registered): void {
    expect(RedirectUriMatcher::matches($requested, [$registered], true))->toBeTrue();
})->with([
    'IPv4 without a registered port' => ['http://127.0.0.1:53682/callback', 'http://127.0.0.1/callback'],
    'IPv4 with another registered port' => ['http://127.0.0.1:53682/callback', 'http://127.0.0.1:3118/callback'],
    'IPv6' => ['http://[::1]:53682/callback', 'http://[::1]/callback'],
    'localhost' => ['http://localhost:49152/callback', 'http://localhost/callback'],
    'with the same query' => ['http://127.0.0.1:1234/callback?x=1', 'http://127.0.0.1/callback?x=1'],
]);

it('refuses a redirect URI of a native client that differs in more than the loopback port', function (string $requested, string $registered): void {
    expect(RedirectUriMatcher::matches($requested, [$registered], true))->toBeFalse();
})->with([
    'another loopback path' => ['http://127.0.0.1:53682/elsewhere', 'http://127.0.0.1/callback'],
    'another loopback query' => ['http://127.0.0.1:53682/callback?x=2', 'http://127.0.0.1/callback?x=1'],
    'another loopback host' => ['http://localhost:53682/callback', 'http://127.0.0.1/callback'],
    'HTTPS on a loopback host' => ['https://127.0.0.1:53682/callback', 'https://127.0.0.1/callback'],
    'HTTP instead of HTTPS' => ['http://client.example.test/callback', 'https://client.example.test/callback'],
    'another port on a non-loopback host' => ['https://client.example.test:8443/callback', 'https://client.example.test/callback'],
    'another host' => ['https://attacker.example.test/callback', 'https://client.example.test/callback'],
    'a fragment' => ['http://127.0.0.1:53682/callback#x', 'http://127.0.0.1/callback'],
    'user information' => ['http://user@127.0.0.1:53682/callback', 'http://127.0.0.1/callback'],
    'a host that only starts like a loopback host' => ['http://127.0.0.1.example.test:53682/callback', 'http://127.0.0.1/callback'],
    'another loopback address' => ['http://127.0.0.2:53682/callback', 'http://127.0.0.2/callback'],
]);

it('refuses a plain HTTP redirect URI outside the supported loopback hosts, even for a native client and when it is registered exactly', function (string $uri): void {
    expect(RedirectUriMatcher::matches($uri, [$uri], true))->toBeFalse();
})->with([
    'a public host' => ['http://client.example.test/callback'],
    'a host that only starts like a loopback host' => ['http://127.0.0.1.example.test/callback'],
    'a private address' => ['http://192.168.1.10/callback'],
    'another loopback address' => ['http://127.0.0.2/callback'],
    'the unspecified address' => ['http://0.0.0.0/callback'],
    'an IPv4-mapped IPv6 loopback address' => ['http://[::ffff:127.0.0.1]/callback'],
    'a localhost subdomain' => ['http://app.localhost/callback'],
    'another scheme' => ['ftp://client.example.test/callback'],
]);

it('accepts a registered HTTPS or loopback redirect URI of a native client that is requested exactly', function (string $uri): void {
    expect(RedirectUriMatcher::matches($uri, [$uri], true))->toBeTrue();
})->with([
    'HTTPS' => ['https://client.example.test/callback'],
    'IPv4 loopback' => ['http://127.0.0.1:3118/callback'],
    'IPv6 loopback' => ['http://[::1]:3118/callback'],
    'localhost' => ['http://localhost:3118/callback'],
]);

it('refuses a plain HTTP loopback redirect URI of a client that is not native, even when it is registered exactly', function (string $requested, string $registered): void {
    expect(RedirectUriMatcher::matches($requested, [$registered], false))->toBeFalse()
        ->and(RedirectUriMatcher::isAllowed($registered, false))->toBeFalse();
})->with([
    'IPv4 loopback, exact' => ['http://127.0.0.1:3118/callback', 'http://127.0.0.1:3118/callback'],
    'IPv6 loopback, exact' => ['http://[::1]:3118/callback', 'http://[::1]:3118/callback'],
    'localhost, exact' => ['http://localhost/callback', 'http://localhost/callback'],
    'IPv4 loopback, another port' => ['http://127.0.0.1:53682/callback', 'http://127.0.0.1/callback'],
    'localhost, another port' => ['http://localhost:49152/callback', 'http://localhost/callback'],
]);

it('allows HTTPS redirect URIs for every client, and plain HTTP only on a supported loopback host of a native client', function (string $uri, bool $native, bool $allowed): void {
    expect(RedirectUriMatcher::isAllowed($uri, $native))->toBe($allowed);
})->with([
    'HTTPS, web client' => ['https://client.example.test/callback', false, true],
    'HTTPS on a loopback host, web client' => ['https://127.0.0.1/callback', false, true],
    'HTTP loopback, web client' => ['http://127.0.0.1/callback', false, false],
    'HTTP loopback, native client' => ['http://127.0.0.1/callback', true, true],
    'HTTP IPv6 loopback, native client' => ['http://[::1]:3118/callback', true, true],
    'HTTP localhost, native client' => ['http://localhost/callback', true, true],
    'HTTP on another loopback address, native client' => ['http://127.0.0.2/callback', true, false],
    'HTTP outside loopback, native client' => ['http://client.example.test/callback', true, false],
    'a fragment, native client' => ['https://client.example.test/callback#x', true, false],
]);

it('refuses every redirect URI when none is registered', function (): void {
    expect(RedirectUriMatcher::matches('http://127.0.0.1:53682/callback', [], true))->toBeFalse();
});
