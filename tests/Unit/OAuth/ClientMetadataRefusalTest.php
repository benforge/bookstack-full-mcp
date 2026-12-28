<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\ClientMetadataDocument;
use BookStackFullMcp\OAuth\InvalidClientMetadata;
use BookStackFullMcp\OAuth\RedirectUriMatcher;

/**
 * A public client document of a native client, with the changes. A null
 * value removes the field.
 *
 * @param array<array-key, mixed> $changes
 */
function publicClientDocument(string $clientId, array $changes = []): string
{
    return (string) json_encode(array_filter($changes + [
        'client_id' => $clientId,
        'redirect_uris' => ['http://127.0.0.1/callback'],
        'token_endpoint_auth_method' => 'none',
    ], static fn (mixed $value): bool => $value !== null));
}

it('refuses an empty client identifier, even when the document gives the same empty client_id', function (): void {
    expect(fn (): mixed => ClientMetadataDocument::parse('', publicClientDocument(''), true))
        ->toThrow(InvalidClientMetadata::class, 'Invalid client metadata: client_id is not the URL of the document.');
});

it('names the field and the supported values when a document asks for more than this server supports', function (array $changes, string $message): void {
    $clientId = 'https://client.example.test/oauth/client.json';

    expect(fn (): mixed => ClientMetadataDocument::parse($clientId, publicClientDocument($clientId, $changes), true))
        ->toThrow(InvalidClientMetadata::class, $message);
})->with([
    'a grant type' => [['grant_types' => ['client_credentials']], 'Invalid client metadata: grant_types asks for more than authorization_code and refresh_token.'],
    'a response type' => [['response_types' => ['token']], 'Invalid client metadata: response_types asks for more than code.'],
]);

it('refuses a redirect URI without a host, even with the HTTPS scheme', function (string $uri): void {
    expect(RedirectUriMatcher::isAllowed($uri, true))->toBeFalse()
        ->and(RedirectUriMatcher::isAllowed($uri, false))->toBeFalse();
})->with([
    'a relative path' => ['https:callback'],
    'an absolute path' => ['https:/callback'],
]);
