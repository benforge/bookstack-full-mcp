<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\ClientMetadataDocument;
use BookStackFullMcp\OAuth\InvalidClientMetadata;

const CLIENT_ID = 'https://client.example.test/oauth/client.json';

/**
 * @param array<array-key, mixed> $changes a null value removes the field
 */
function clientDocument(array $changes = []): string
{
    $document = array_filter($changes + [
        'client_id' => CLIENT_ID,
        'client_name' => 'Example client',
        'redirect_uris' => ['http://127.0.0.1/callback', 'https://client.example.test/callback'],
        'grant_types' => ['authorization_code', 'refresh_token'],
        'response_types' => ['code'],
        'token_endpoint_auth_method' => 'none',
    ], static fn (mixed $value): bool => $value !== null);

    return (string) json_encode($document);
}

it('gives the origin and the path of a client identifier for the log', function (string $clientId, ?string $logged): void {
    expect(ClientMetadataDocument::originAndPath($clientId))->toBe($logged);
})->with([
    'URL' => [CLIENT_ID, CLIENT_ID],
    'port' => ['https://client.example.test:8443/client.json', 'https://client.example.test:8443/client.json'],
    'query' => [CLIENT_ID . '?token=secret', CLIENT_ID],
    'fragment' => [CLIENT_ID . '#secret', CLIENT_ID],
    'user information' => ['https://user:secret@client.example.test/oauth/client.json', CLIENT_ID],
    'no path' => ['https://client.example.test?token=secret', 'https://client.example.test'],
    'other scheme' => ['http://client.example.test/oauth/client.json', 'http://client.example.test/oauth/client.json'],
    'not a URL' => ['unknown-client', null],
    'path only' => ['/oauth/client.json', null],
    'no host' => ['https:///client.json', null],
]);

it('keeps at most 2048 characters of a client identifier for the log', function (string $text, string $logged): void {
    expect(ClientMetadataDocument::bounded($text))->toBe($logged);
})->with([
    'empty' => ['', ''],
    '2048 characters' => [str_repeat('a', 2048), str_repeat('a', 2048)],
    '2049 characters' => [str_repeat('a', 2048) . 'b', str_repeat('a', 2048)],
    'multibyte characters' => [str_repeat('é', 2050), str_repeat('é', 2048)],
]);

it('bounds each client identifier that goes to the log', function (): void {
    $path = 'https://client.example.test/' . str_repeat('p', 2100);
    $other = str_repeat('c', 2100);

    expect(ClientMetadataDocument::originAndPath($path . '?token=secret'))->toBe(substr($path, 0, 2048))
        ->and(ClientMetadataDocument::logIdentifier($path))->toBe(substr($path, 0, 2048))
        ->and(ClientMetadataDocument::logIdentifier($other))->toBe(str_repeat('c', 2048))
        ->and(ClientMetadataDocument::logIdentifier('unknown-client'))->toBe('unknown-client')
        ->and(ClientMetadataDocument::logIdentifier(null))->toBeNull();
});

it('accepts an HTTPS client identifier with a path from an allowed origin', function (string $clientId, bool $accepted): void {
    expect(ClientMetadataDocument::acceptsUrl($clientId, ['https://client.example.test', 'https://other.example.test:8443']))->toBe($accepted);
})->with([
    'allowed origin' => [CLIENT_ID, true],
    'allowed origin with its port' => ['https://other.example.test:8443/client.json', true],
    'plain HTTP' => ['http://client.example.test/oauth/client.json', false],
    'origin outside the list' => ['https://attacker.example.test/client.json', false],
    'allowed host on another port' => ['https://client.example.test:8443/client.json', false],
    'no path' => ['https://client.example.test', false],
    'root path' => ['https://client.example.test/', false],
    'fragment' => ['https://client.example.test/client.json#x', false],
    'user information' => ['https://user@client.example.test/client.json', false],
    'not a URL' => ['example-client', false],
]);

it('accepts a metadata URL of any HTTPS origin when the settings list no origin', function (string $clientId, bool $accepted): void {
    expect(ClientMetadataDocument::acceptsUrl($clientId, null))->toBe($accepted);
})->with([
    'an origin' => [CLIENT_ID, true],
    'an origin with its port' => ['https://attacker.example.test:8443/client.json', true],
    'an address' => ['https://127.0.0.1:8444/client.json', true],
    'plain HTTP' => ['http://client.example.test/oauth/client.json', false],
    'no path' => ['https://client.example.test', false],
    'root path' => ['https://client.example.test/', false],
    'fragment' => ['https://client.example.test/client.json#x', false],
    'user information' => ['https://user@client.example.test/client.json', false],
    'not a URL' => ['example-client', false],
]);

it('gives the redirect URI rule of a native client and of another client', function (bool $native, string $rule): void {
    expect(fn (): mixed => ClientMetadataDocument::parse(CLIENT_ID, clientDocument(['redirect_uris' => ['http://client.example.test/callback']]), $native))
        ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: ' . $rule . '.');
})->with([
    'native' => [true, 'redirect_uris must be absolute HTTPS URIs, or plain HTTP URIs on 127.0.0.1, [::1] or localhost'],
    'not native' => [false, 'redirect_uris must be absolute HTTPS URIs; plain HTTP is allowed only on 127.0.0.1, [::1] or localhost, for a client in native_client_ids'],
]);

it('reads a valid public client document of a native client', function (): void {
    $metadata = ClientMetadataDocument::parse(CLIENT_ID, clientDocument(), true);

    expect($metadata->clientId)->toBe(CLIENT_ID)
        ->and($metadata->name)->toBe('Example client')
        ->and($metadata->redirectUris)->toBe(['http://127.0.0.1/callback', 'https://client.example.test/callback'])
        ->and($metadata->native)->toBeTrue();
});

it('reads a valid public client document of a web client with HTTPS redirect URIs', function (): void {
    $metadata = ClientMetadataDocument::parse(CLIENT_ID, clientDocument(['redirect_uris' => ['https://client.example.test/callback']]), false);

    expect($metadata->redirectUris)->toBe(['https://client.example.test/callback'])
        ->and($metadata->native)->toBeFalse();
});

it('accepts HTTPS redirect URIs, and plain HTTP only on the supported loopback hosts of a native client', function (string $uri): void {
    expect(ClientMetadataDocument::parse(CLIENT_ID, clientDocument(['redirect_uris' => [$uri]]), true)->redirectUris)->toBe([$uri]);
})->with([
    'HTTPS' => ['https://client.example.test/callback'],
    'HTTPS with a port and a query' => ['https://client.example.test:8443/callback?x=1'],
    'IPv4 loopback' => ['http://127.0.0.1/callback'],
    'IPv4 loopback with a port' => ['http://127.0.0.1:3118/callback'],
    'IPv6 loopback' => ['http://[::1]/callback'],
    'IPv6 loopback with a port' => ['http://[::1]:3118/callback'],
    'localhost' => ['http://localhost/callback'],
    'localhost with a port' => ['http://localhost:3118/callback'],
]);

it('refuses a plain HTTP loopback redirect URI of a client that the settings do not qualify as native, whatever the document says', function (array $changes): void {
    expect(fn (): mixed => ClientMetadataDocument::parse(CLIENT_ID, clientDocument($changes), false))
        ->toThrow(InvalidClientMetadata::class, 'redirect_uris');
})->with([
    'a loopback redirect URI next to an HTTPS one' => [[]],
    'a localhost redirect URI' => [['redirect_uris' => ['http://localhost/callback']]],
    'a document that says it is native' => [['application_type' => 'native', 'redirect_uris' => ['http://127.0.0.1/callback']]],
]);

it('uses the client identifier as the name and the authorization code grant by default', function (): void {
    $metadata = ClientMetadataDocument::parse(CLIENT_ID, clientDocument(['client_name' => null, 'grant_types' => null, 'response_types' => null]), true);

    expect($metadata->name)->toBe(CLIENT_ID);
});

it('refuses a document that does not describe a public client of this server, even for a native client', function (array $changes, string $reason): void {
    expect(fn (): mixed => ClientMetadataDocument::parse(CLIENT_ID, clientDocument($changes), true))
        ->toThrow(InvalidClientMetadata::class, $reason);
})->with([
    'another client_id' => [['client_id' => 'https://client.example.test/other.json'], 'client_id'],
    'no authentication method' => [['token_endpoint_auth_method' => null], 'public'],
    'a confidential client' => [['token_endpoint_auth_method' => 'client_secret_basic'], 'public'],
    'no redirect URI' => [['redirect_uris' => []], 'redirect_uris'],
    'a redirect URI that is not a string' => [['redirect_uris' => [42]], 'redirect_uris'],
    'a relative redirect URI' => [['redirect_uris' => ['/callback']], 'redirect_uris'],
    'a redirect URI with a fragment' => [['redirect_uris' => ['https://client.example.test/callback#x']], 'redirect_uris'],
    'a plain HTTP redirect URI outside loopback' => [['redirect_uris' => ['http://client.example.test/callback']], 'redirect_uris'],
    'a plain HTTP redirect URI next to a valid one' => [['redirect_uris' => ['https://client.example.test/callback', 'http://client.example.test/callback']], 'redirect_uris'],
    'a plain HTTP redirect URI on a host that only starts like a loopback host' => [['redirect_uris' => ['http://127.0.0.1.example.test/callback']], 'redirect_uris'],
    'a plain HTTP redirect URI on a private address' => [['redirect_uris' => ['http://192.168.1.10/callback']], 'redirect_uris'],
    'a plain HTTP redirect URI on another loopback address' => [['redirect_uris' => ['http://127.0.0.2/callback']], 'redirect_uris'],
    'a redirect URI with another scheme' => [['redirect_uris' => ['ftp://client.example.test/callback']], 'redirect_uris'],
    'an unsupported grant type' => [['grant_types' => ['authorization_code', 'client_credentials']], 'grant_types'],
    'an unsupported response type' => [['response_types' => ['token']], 'response_types'],
    'a name that is not a string' => [['client_name' => ['x']], 'client_name'],
]);

it('refuses a document that is not a JSON object', function (string $body): void {
    expect(fn (): mixed => ClientMetadataDocument::parse(CLIENT_ID, $body, true))
        ->toThrow(InvalidClientMetadata::class, 'JSON object');
})->with(['not JSON' => ['{'], 'a list' => ['[]'], 'a string' => ['"x"']]);
