<?php

declare(strict_types=1);

use BookStackFullMcp\Module\Endpoints;

it('accepts an HTTPS issuer and a plain HTTP issuer on a loopback host', function (string $url): void {
    expect(Endpoints::isSecureIssuer($url))->toBeTrue();
})->with([
    'https://bookstack.example.test',
    'HTTPS://BookStack.example.test:8443/wiki',
    'http://localhost',
    'HTTP://LOCALHOST:8080',
    'http://127.0.0.1:8080/wiki',
    'http://[::1]',
    'http://[::1]:8080',
]);

it('refuses another issuer', function (mixed $url): void {
    expect(Endpoints::isSecureIssuer($url))->toBeFalse();
})->with([
    'public plain HTTP host' => 'http://bookstack.example.test',
    'other loopback address' => 'http://127.0.0.2',
    'host that starts with localhost' => 'http://localhost.example.test',
    'loopback address in a longer host' => 'http://127.0.0.1.example.test',
    'other IPv6 address' => 'http://[::2]',
    'other scheme' => 'ftp://localhost',
    'no scheme' => 'bookstack.example.test',
    'no host' => 'https://',
    'empty IPv6 host' => 'https://[]',
    'malformed URL' => 'http://:80',
    'empty APP_URL' => '',
    'no APP_URL' => null,
]);
