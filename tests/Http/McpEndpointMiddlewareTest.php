<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/*
 * The MCP endpoint checks the Origin and the MCP headers of each request. A
 * web page of another site must not call it with the token of a user.
 */

it('refuses an MCP call with the Origin of another site, also with a valid token', function (): void {
    $token = OAuth::issue('reader', OAuth::READ)->accessToken;

    $refused = Mcp::legacy($token, 'tools/list', headers: ['Origin' => 'https://other-site.example']);
    $accepted = Mcp::legacy($token, 'tools/list', headers: ['Origin' => Fixtures::get()->baseUrl()]);

    expect($refused->status)->toBe(403)
        ->and(Json::get($refused->json(), 'error.message'))->toBe('Forbidden: The request origin is not allowed.')
        ->and($accepted->status)->toBe(200);
});

it('refuses an MCP call whose Mcp-Method header does not match the body', function (): void {
    $response = Mcp::modern(OAuth::issue('reader', OAuth::READ)->accessToken, 'tools/list', [], ['Mcp-Method' => 'tools/call']);

    expect($response->status)->toBe(400)
        ->and(Json::get($response->json(), 'error.message'))->toContain('Header mismatch');
});
