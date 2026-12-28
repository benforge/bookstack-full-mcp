<?php

declare(strict_types=1);

use BookStackFullMcp\Http\PendingAuthorization;
use GuzzleHttp\Psr7\ServerRequest;

it('keeps in the session only the authorization parameters that have a string value', function (): void {
    $request = (new ServerRequest('GET', 'https://wiki.test/mcp-oauth/authorize'))->withQueryParams([
        'response_type' => 'code',
        'client_id' => 'https://client.test/client.json',
        'redirect_uri' => 'https://client.test/callback',
        'scope' => 'mcp:read',
        'state' => ['first', 'second'],
        'code_challenge' => 'challenge',
        'code_challenge_method' => 'S256',
        'resource' => 'https://other.test/mcp',
        'prompt' => 'none',
    ]);

    expect(PendingAuthorization::sessionData($request, 'https://wiki.test/mcp'))->toBe([
        'query' => [
            'response_type' => 'code',
            'client_id' => 'https://client.test/client.json',
            'redirect_uri' => 'https://client.test/callback',
            'scope' => 'mcp:read',
            'code_challenge' => 'challenge',
            'code_challenge_method' => 'S256',
        ],
        'resource' => 'https://wiki.test/mcp',
    ]);
});

it('rejects a pending authorization whose query is not a list of parameters', function (): void {
    expect(PendingAuthorization::fromSession(['query' => 'response_type=code', 'resource' => 'https://wiki.test/mcp']))->toBeNull();
});
