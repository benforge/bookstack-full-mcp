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

    expect(PendingAuthorization::sessionData($request, 'https://wiki.test/mcp', 'https://client.test/callback'))->toBe([
        'query' => [
            'response_type' => 'code',
            'client_id' => 'https://client.test/client.json',
            'redirect_uri' => 'https://client.test/callback',
            'scope' => 'mcp:read',
            'code_challenge' => 'challenge',
            'code_challenge_method' => 'S256',
        ],
        'resource' => 'https://wiki.test/mcp',
        'redirect_uri' => 'https://client.test/callback',
    ]);
});

it('keeps the redirect URI that the consent page showed apart from the parameters that the decision validates again', function (): void {
    $request = (new ServerRequest('GET', 'https://wiki.test/mcp-oauth/authorize'))->withQueryParams([
        'response_type' => 'code',
        'client_id' => 'bsfm-client',
        'code_challenge' => 'challenge',
    ]);

    $data = PendingAuthorization::sessionData($request, 'https://wiki.test/mcp', 'https://client.test/only-callback');
    $pending = PendingAuthorization::fromSession($data);

    expect($data)->toBe([
        'query' => ['response_type' => 'code', 'client_id' => 'bsfm-client', 'code_challenge' => 'challenge'],
        'resource' => 'https://wiki.test/mcp',
        'redirect_uri' => 'https://client.test/only-callback',
    ])
        ->and($pending?->redirectUri)->toBe('https://client.test/only-callback')
        ->and($pending?->request('https://wiki.test/mcp-oauth/authorize')->getQueryParams())->toBe($data['query']);
});

it('rejects a pending authorization whose query is not a list of parameters', function (): void {
    expect(PendingAuthorization::fromSession(['query' => 'response_type=code', 'resource' => 'https://wiki.test/mcp', 'redirect_uri' => 'https://client.test/callback']))->toBeNull();
});

it('rejects a pending authorization without the redirect URI that the consent page showed', function (mixed $redirectUri): void {
    $value = ['query' => ['response_type' => 'code'], 'resource' => 'https://wiki.test/mcp'];

    expect(PendingAuthorization::fromSession($redirectUri === null ? $value : $value + ['redirect_uri' => $redirectUri]))->toBeNull();
})->with([
    'missing' => [null],
    'not a string' => [['https://client.test/callback']],
]);
