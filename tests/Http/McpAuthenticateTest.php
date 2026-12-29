<?php

declare(strict_types=1);

use BookStackFullMcp\OAuth\Scopes;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Http;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use Illuminate\Process\Factory;
use Illuminate\Process\PendingProcess;

/**
 * The challenge of the MCP endpoint, with its parameters before the resource metadata.
 */
function httpAuthenticateChallenge(string $parameters = ''): string
{
    return 'Bearer ' . $parameters . 'resource_metadata="' . Fixtures::get()->baseUrl() . '/.well-known/oauth-protected-resource/mcp"';
}

it('answers an empty bearer token as a request without a token', function (): void {
    $response = Http::json('POST', Mcp::url(), ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], [
        'MCP-Protocol-Version' => Mcp::CURRENT,
        'Authorization' => 'Bearer ,not-a-token',
    ]);

    expect($response->status)->toBe(401)
        ->and($response->json())->toBe(['error' => 'unauthorized'])
        ->and($response->header('WWW-Authenticate'))->toBe(httpAuthenticateChallenge('scope="mcp:read mcp:write", '));
});

it('keeps write access when it asks for read access, on a request without a tool', function (): void {
    $response = Mcp::legacy(OAuth::token('writer', Scopes::WRITE)->accessToken, 'tools/list');

    expect($response->status)->toBe(403)
        ->and($response->header('WWW-Authenticate'))->toBe(httpAuthenticateChallenge('error="insufficient_scope", scope="mcp:write mcp:read", '));
});

it('asks for the scope of a tool only in a tools/call message', function (): void {
    $response = Mcp::legacy(OAuth::token('writer', OAuth::READ)->accessToken, 'tools/list', ['name' => 'bookstack_pages_create']);

    expect($response->status)->toBe(200)
        ->and(Json::get($response->json(), 'result.tools'))->toBeArray();
});

it('binds the identity of an MCP request to this request only, in one application', function (): void {
    $fixtures = Fixtures::get();
    $file = tempnam(sys_get_temp_dir(), 'bsfm-token-');
    if ($file === false) {
        throw new RuntimeException('Cannot make the token file.');
    }

    try {
        file_put_contents($file, OAuth::token('writer', OAuth::READ)->accessToken);
        $result = (new PendingProcess(new Factory()))->run(['php', __DIR__ . '/Probes/identity.php', $fixtures->instancePath(), $file]);
    } finally {
        unlink($file);
    }

    expect($result->exitCode())->toBe(0)
        ->and(json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR))->toBe([
            'status' => 204,
            'account' => $fixtures->userId('writer'),
            'identity after' => false,
        ]);
});
