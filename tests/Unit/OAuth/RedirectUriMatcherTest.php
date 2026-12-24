<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\RedirectUriMatcher;

it('accepts a redirect URI that is registered exactly', function (): void {
    expect(RedirectUriMatcher::matches('https://client.example.test/callback', ['https://client.example.test/callback']))->toBeTrue();
});

it('accepts any port on a loopback redirect URI when the rest is exact', function (string $requested, string $registered): void {
    expect(RedirectUriMatcher::matches($requested, [$registered]))->toBeTrue();
})->with([
    'IPv4 without a registered port' => ['http://127.0.0.1:53682/callback', 'http://127.0.0.1/callback'],
    'IPv4 with another registered port' => ['http://127.0.0.1:53682/callback', 'http://127.0.0.1:3118/callback'],
    'IPv6' => ['http://[::1]:53682/callback', 'http://[::1]/callback'],
    'localhost' => ['http://localhost:49152/callback', 'http://localhost/callback'],
    'with the same query' => ['http://127.0.0.1:1234/callback?x=1', 'http://127.0.0.1/callback?x=1'],
]);

it('refuses a redirect URI that differs in more than the loopback port', function (string $requested, string $registered): void {
    expect(RedirectUriMatcher::matches($requested, [$registered]))->toBeFalse();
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
]);

it('refuses a plain HTTP redirect URI outside loopback, even when it is registered exactly', function (string $uri): void {
    expect(RedirectUriMatcher::matches($uri, [$uri]))->toBeFalse();
})->with([
    'a public host' => ['http://client.example.test/callback'],
    'a host that only starts like a loopback host' => ['http://127.0.0.1.example.test/callback'],
    'a private address' => ['http://192.168.1.10/callback'],
    'another scheme' => ['ftp://client.example.test/callback'],
]);

it('accepts a registered HTTPS or loopback redirect URI that is requested exactly', function (string $uri): void {
    expect(RedirectUriMatcher::matches($uri, [$uri]))->toBeTrue();
})->with([
    'HTTPS' => ['https://client.example.test/callback'],
    'IPv4 loopback' => ['http://127.0.0.1:3118/callback'],
    'IPv6 loopback' => ['http://[::1]:3118/callback'],
    'localhost' => ['http://localhost:3118/callback'],
]);

it('refuses every redirect URI when none is registered', function (): void {
    expect(RedirectUriMatcher::matches('http://127.0.0.1:53682/callback', []))->toBeFalse();
});
