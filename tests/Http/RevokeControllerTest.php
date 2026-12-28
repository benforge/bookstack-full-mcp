<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Http;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

it('refuses revocation without a client ID and keeps the token active', function (): void {
    $tokens = OAuth::issue('reader', OAuth::READ);
    $response = Http::send('POST', OAuth::endpoint('revocation_endpoint'), ['Accept' => 'application/json'], [
        'token' => $tokens->accessToken,
    ]);

    expect($response->status)->toBe(400)
        ->and($response->json())->toBe(['error' => 'invalid_request'])
        ->and(Mcp::initialize($tokens->accessToken, Mcp::CURRENT)->status)->toBe(200);
});
