<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Http;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

it('publishes the protected resource metadata of the MCP endpoint at both well-known paths', function (string $path): void {
    $fixtures = Fixtures::get();
    $response = Http::send('GET', $fixtures->baseUrl() . $path, ['Accept' => 'application/json']);

    expect($response->status)->toBe(200);

    $metadata = $response->json();

    expect(Json::get($metadata, 'resource'))->toBe($fixtures->resource())
        ->and(Json::get($metadata, 'authorization_servers'))->toBe([$fixtures->baseUrl()])
        ->and(Json::get($metadata, 'scopes_supported'))->toBe(['mcp:read', 'mcp:write'])
        ->and(Json::get($metadata, 'bearer_methods_supported'))->toBe(['header']);
})->with([
    'path of the resource' => '/.well-known/oauth-protected-resource/mcp',
    'root path' => '/.well-known/oauth-protected-resource',
]);

it('publishes authorization server metadata for CIMD, PKCE S256 and RFC 9207, without DCR', function (): void {
    $fixtures = Fixtures::get();
    $metadata = OAuth::metadata();

    expect(Json::get($metadata, 'issuer'))->toBe($fixtures->baseUrl())
        ->and(Json::get($metadata, 'response_types_supported'))->toBe(['code'])
        ->and(Json::get($metadata, 'grant_types_supported'))->toBe(['authorization_code', 'refresh_token'])
        ->and(Json::get($metadata, 'code_challenge_methods_supported'))->toBe(['S256'])
        ->and(Json::get($metadata, 'token_endpoint_auth_methods_supported'))->toBe(['none'])
        ->and(Json::get($metadata, 'revocation_endpoint_auth_methods_supported'))->toBe(['none'])
        ->and(Json::get($metadata, 'client_id_metadata_document_supported'))->toBeTrue()
        ->and(Json::get($metadata, 'authorization_response_iss_parameter_supported'))->toBeTrue()
        ->and(Json::get($metadata, 'scopes_supported'))->toBe(['mcp:read', 'mcp:write'])
        ->and($metadata)->not->toHaveKey('registration_endpoint')
        ->and(OAuth::endpoint('authorization_endpoint'))->toBe($fixtures->baseUrl() . '/mcp-oauth/authorize')
        ->and(OAuth::endpoint('token_endpoint'))->toBe($fixtures->baseUrl() . '/mcp-oauth/token')
        ->and(OAuth::endpoint('revocation_endpoint'))->toBe($fixtures->baseUrl() . '/mcp-oauth/revoke');
});

it('answers an MCP call without a token with a 401 that points to the resource metadata', function (): void {
    $fixtures = Fixtures::get();
    $response = Mcp::initialize(null, Mcp::CURRENT);

    expect($response->status)->toBe(401)
        ->and($response->header('WWW-Authenticate'))->toStartWith('Bearer ')
        ->toContain('resource_metadata="' . $fixtures->baseUrl() . '/.well-known/oauth-protected-resource/mcp"');
});

it('answers GET and DELETE on the MCP endpoint with 405, as there is no server stream', function (string $method): void {
    $response = Http::send($method, Fixtures::get()->resource(), ['Accept' => 'text/event-stream']);

    expect($response->status)->toBe(405)
        ->and($response->header('Allow'))->toBe('POST');
})->with(['GET', 'DELETE']);

it('asks for content access only on first connection', function (): void {
    $response = Mcp::initialize(null, Mcp::CURRENT);
    expect($response->status)->toBe(401)
        ->and($response->header('WWW-Authenticate'))->toContain('scope="mcp:read mcp:write"');

    $consent = OAuth::code('auditor', OAuth::WRITE)['consent'];
    expect($consent)->toContain('mcp:read', 'mcp:write');
    expect($consent)->not->toContain('mcp:admin');
    expect($consent)->not->toContain('audit log');
});
