<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\RedirectSite;

it('gives the host of a redirect URI as the URI gives it', function (string $uri, string $host): void {
    expect(RedirectSite::fromUri($uri)->host)->toBe($host);
})->with([
    'an HTTPS site' => ['https://app.example.test/callback', 'app.example.test'],
    'a port and a query' => ['https://app.example.test:8443/callback?x=1', 'app.example.test'],
    'IPv6 loopback' => ['http://[::1]:53305/callback', '[::1]'],
    'a Unicode IDN' => ['https://bücher.example.test/callback', 'bücher.example.test'],
    'an IDN in its ASCII form' => ['https://xn--bcher-kva.example.test/callback', 'xn--bcher-kva.example.test'],
    'upper case' => ['https://App.Example.Test/callback', 'App.Example.Test'],
]);

it('tells when the host of a redirect URI is on this computer', function (string $uri, bool $local): void {
    expect(RedirectSite::fromUri($uri)->local)->toBe($local);
})->with([
    'IPv4 loopback' => ['http://127.0.0.1:53305/callback', true],
    'IPv6 loopback' => ['http://[::1]:53305/callback', true],
    'localhost' => ['http://localhost:53305/callback', true],
    'HTTPS on localhost' => ['https://localhost/callback', true],
    'localhost in upper case' => ['https://LocalHost/callback', true],
    'an HTTPS site' => ['https://app.example.test/callback', false],
    'a host that only starts like a loopback host' => ['https://127.0.0.1.example.test/callback', false],
    'a host that only ends like localhost' => ['https://notlocalhost/callback', false],
]);

it('refuses a URI without a host', function (string $uri): void {
    expect(fn (): RedirectSite => RedirectSite::fromUri($uri))
        ->toThrow(InvalidArgumentException::class, 'The redirect URI has no host.');
})->with([
    'a relative URI' => ['/callback'],
    'a URI that parse_url refuses' => ['http:///callback'],
]);
