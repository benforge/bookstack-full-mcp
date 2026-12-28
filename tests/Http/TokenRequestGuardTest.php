<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Http;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\TokenSet;

it('keeps the granted resource when a refresh omits the resource parameter', function (): void {
    $tokens = OAuth::issue('reader', OAuth::READ);
    $fields = OAuth::refreshFields($tokens->refreshToken);
    unset($fields['resource']);

    $response = Http::send('POST', OAuth::endpoint('token_endpoint'), ['Accept' => 'application/json'], $fields);

    expect($response->status)->toBe(200);
    $rotated = TokenSet::from($response->json());
    expect(Mcp::initialize($rotated->accessToken, Mcp::CURRENT)->status)->toBe(200)
        ->and(Mcp::initialize($tokens->accessToken, Mcp::CURRENT)->status)->toBe(401);
});
