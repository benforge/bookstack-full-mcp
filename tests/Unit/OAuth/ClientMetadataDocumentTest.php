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

it('reads a valid public client document', function (): void {
    $metadata = ClientMetadataDocument::parse(CLIENT_ID, clientDocument());

    expect($metadata->clientId)->toBe(CLIENT_ID)
        ->and($metadata->name)->toBe('Example client')
        ->and($metadata->redirectUris)->toBe(['http://127.0.0.1/callback', 'https://client.example.test/callback']);
});

it('uses the client identifier as the name and the authorization code grant by default', function (): void {
    $metadata = ClientMetadataDocument::parse(CLIENT_ID, clientDocument(['client_name' => null, 'grant_types' => null, 'response_types' => null]));

    expect($metadata->name)->toBe(CLIENT_ID);
});

it('refuses a document that does not describe a public client of this server', function (array $changes, string $reason): void {
    expect(fn (): mixed => ClientMetadataDocument::parse(CLIENT_ID, clientDocument($changes)))
        ->toThrow(InvalidClientMetadata::class, $reason);
})->with([
    'another client_id' => [['client_id' => 'https://client.example.test/other.json'], 'client_id'],
    'no authentication method' => [['token_endpoint_auth_method' => null], 'public'],
    'a confidential client' => [['token_endpoint_auth_method' => 'client_secret_basic'], 'public'],
    'no redirect URI' => [['redirect_uris' => []], 'redirect_uris'],
    'a redirect URI that is not a string' => [['redirect_uris' => [42]], 'redirect_uris'],
    'a relative redirect URI' => [['redirect_uris' => ['/callback']], 'redirect_uris'],
    'a redirect URI with a fragment' => [['redirect_uris' => ['https://client.example.test/callback#x']], 'redirect_uris'],
    'an unsupported grant type' => [['grant_types' => ['authorization_code', 'client_credentials']], 'grant_types'],
    'an unsupported response type' => [['response_types' => ['token']], 'response_types'],
    'a name that is not a string' => [['client_name' => ['x']], 'client_name'],
]);

it('refuses a document that is not a JSON object', function (string $body): void {
    expect(fn (): mixed => ClientMetadataDocument::parse(CLIENT_ID, $body))
        ->toThrow(InvalidClientMetadata::class, 'JSON object');
})->with(['not JSON' => ['{'], 'a list' => ['[]'], 'a string' => ['"x"']]);
