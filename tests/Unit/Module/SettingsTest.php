<?php

declare(strict_types=1);

use BookStackFullMcp\Module\InvalidSettings;
use BookStackFullMcp\Module\Settings;

it('has no metadata origin and no client by default', function (): void {
    $settings = Settings::defaults();

    expect($settings->clientMetadataOrigins)->toBe([])
        ->and($settings->client('anything'))->toBeNull()
        ->and(Settings::fromArray($settings->toArray()))->toEqual($settings);
});

it('reads the metadata origins and the preregistered clients', function (): void {
    $settings = Settings::fromArray([
        'client_metadata_origins' => ['https://claude.ai', 'https://127.0.0.1:8444'],
        'clients' => [[
            'client_id' => 'my-client',
            'client_name' => 'My client',
            'redirect_uris' => ['http://localhost/callback'],
        ]],
    ]);
    $client = $settings->client('my-client');

    expect($settings->clientMetadataOrigins)->toBe(['https://claude.ai', 'https://127.0.0.1:8444'])
        ->and($client?->clientId)->toBe('my-client')
        ->and($client?->name)->toBe('My client')
        ->and($client?->redirectUris)->toBe(['http://localhost/callback'])
        ->and($settings->client('other'))->toBeNull();
});

it('accepts preregistered HTTPS redirect URIs and plain HTTP only on the supported loopback hosts', function (): void {
    $uris = ['https://client.example.test/cb', 'http://127.0.0.1/cb', 'http://[::1]:3118/cb', 'http://localhost/cb'];
    $settings = Settings::fromArray(['client_metadata_origins' => [], 'clients' => [['client_id' => 'x', 'redirect_uris' => $uris]]]);

    expect($settings->client('x')?->redirectUris)->toBe($uris);
});

it('refuses settings that it cannot apply safely', function (array $settings, string $reason): void {
    expect(fn (): Settings => Settings::fromArray($settings))->toThrow(InvalidSettings::class, $reason);
})->with([
    'origins that are not a list' => [['client_metadata_origins' => 'https://claude.ai', 'clients' => []], 'client_metadata_origins'],
    'an HTTP origin' => [['client_metadata_origins' => ['http://claude.ai'], 'clients' => []], 'client_metadata_origins'],
    'an origin with a path' => [['client_metadata_origins' => ['https://claude.ai/x'], 'clients' => []], 'client_metadata_origins'],
    'clients that are not a list' => [['client_metadata_origins' => [], 'clients' => 'x'], 'clients'],
    'a client without an identifier' => [['client_metadata_origins' => [], 'clients' => [['client_name' => 'x', 'redirect_uris' => ['http://localhost/cb']]]], 'client_id'],
    'a client without a redirect URI' => [['client_metadata_origins' => [], 'clients' => [['client_id' => 'x', 'client_name' => 'x', 'redirect_uris' => []]]], 'redirect_uris'],
    'a client with a relative redirect URI' => [['client_metadata_origins' => [], 'clients' => [['client_id' => 'x', 'client_name' => 'x', 'redirect_uris' => ['/cb']]]], 'redirect_uris'],
    'a client with a plain HTTP redirect URI outside loopback' => [['client_metadata_origins' => [], 'clients' => [['client_id' => 'x', 'client_name' => 'x', 'redirect_uris' => ['http://client.example.test/cb']]]], 'redirect_uris'],
    'a client with a plain HTTP redirect URI next to a valid one' => [['client_metadata_origins' => [], 'clients' => [['client_id' => 'x', 'client_name' => 'x', 'redirect_uris' => ['http://localhost/cb', 'http://client.example.test/cb']]]], 'redirect_uris'],
    'two clients with one identifier' => [['client_metadata_origins' => [], 'clients' => [
        ['client_id' => 'x', 'client_name' => 'x', 'redirect_uris' => ['http://localhost/cb']],
        ['client_id' => 'x', 'client_name' => 'y', 'redirect_uris' => ['http://localhost/cb']],
    ]], 'client_id'],
]);
