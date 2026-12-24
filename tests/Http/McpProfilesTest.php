<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/**
 * The closed registry of the module, with the effect hints of each tool.
 */
const HTTP_EXPECTED_TOOLS = [
    'bookstack_pages_create' => ['readOnlyHint' => false, 'destructiveHint' => false],
    'bookstack_pages_read' => ['readOnlyHint' => true, 'destructiveHint' => false],
];

/**
 * @return array<string, array{readOnlyHint: mixed, destructiveHint: mixed}>
 */
function httpToolHints(HttpResponse $response): array
{
    $tools = Json::get($response->json(), 'result.tools');
    $hints = [];

    foreach (is_array($tools) ? $tools : [] as $tool) {
        if (is_array($tool) && is_string($tool['name'] ?? null)) {
            $annotations = is_array($tool['annotations'] ?? null) ? $tool['annotations'] : [];
            $hints[$tool['name']] = [
                'readOnlyHint' => $annotations['readOnlyHint'] ?? null,
                'destructiveHint' => $annotations['destructiveHint'] ?? null,
            ];
        }
    }

    ksort($hints);

    return $hints;
}

/**
 * Negotiates the profile as a client of that profile does.
 */
function httpNegotiate(string $token, string $profile): HttpResponse
{
    return $profile === Mcp::MODERN
        ? Mcp::modern($token, 'server/discover')
        : Mcp::initialize($token, $profile);
}

/**
 * Ends the handshake of a profile with initialize. Profile 2026-07-28 has no handshake.
 */
function httpInitialized(string $token, string $profile): ?HttpResponse
{
    return $profile === Mcp::MODERN ? null : Mcp::notify($token, 'notifications/initialized', $profile);
}

function httpListTools(string $token, string $profile): HttpResponse
{
    return $profile === Mcp::MODERN
        ? Mcp::modern($token, 'tools/list')
        : Mcp::legacy($token, 'tools/list', [], $profile);
}

dataset('profiles', [
    '2026-07-28 with server/discover' => [Mcp::MODERN],
    '2025-11-25 with initialize' => [Mcp::CURRENT],
    '2025-06-18 for Codex with initialize' => [Mcp::CODEX],
]);

it('negotiates the profile, ends the handshake, discovers the read tool and calls it', function (string $profile): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $page = $fixtures->pageId('shared');

    $negotiation = httpNegotiate($token, $profile);
    $initialized = httpInitialized($token, $profile);
    $tools = httpListTools($token, $profile);
    $call = Mcp::callTool($token, 'bookstack_pages_read', ['id' => $page], $profile);
    $native = $fixtures->nativeApi('GET', 'pages/' . $page)->json();

    expect($negotiation->status)->toBe(200)
        ->and($profile === Mcp::MODERN
            ? Json::get($negotiation->json(), 'result.supportedVersions')
            : Json::get($negotiation->json(), 'result.protocolVersion'))
        ->toBe($profile === Mcp::MODERN ? [Mcp::MODERN] : $profile)
        // Streamable HTTP accepts a notification with 202 and no body.
        ->and($initialized === null ? null : [$initialized->status, $initialized->body])
        ->toBe($profile === Mcp::MODERN ? null : [202, ''])
        ->and($tools->status)->toBe(200)
        ->and(httpToolHints($tools))->toBe(HTTP_EXPECTED_TOOLS)
        ->and($call->status)->toBe(200)
        ->and(Json::get($call->json(), 'result.isError'))->toBeFalse()
        ->and(Json::get($call->json(), 'result.structuredContent.id'))->toBe($page)
        ->and(Json::get($call->json(), 'result.structuredContent.name'))->toBe(Json::get($native, 'name'))
        ->and(Json::get($call->json(), 'result.structuredContent.html'))->toBe(Json::get($native, 'html'));
})->with('profiles');

it('answers an unknown initialize version with a version it supports', function (): void {
    $response = Mcp::initialize(OAuth::token('writer', OAuth::READ)->accessToken, '2024-01-01');

    expect($response->status)->toBe(200)
        ->and(Json::get($response->json(), 'result.protocolVersion'))->toBe(Mcp::CURRENT);
});

it('refuses a modern request whose Mcp-Method header does not match the body', function (): void {
    $response = Mcp::modern(OAuth::token('writer', OAuth::READ)->accessToken, 'tools/list', [], ['Mcp-Method' => 'tools/call']);

    expect($response->status)->toBe(400)
        ->and(Json::get($response->json(), 'error.message'))->toContain('Header mismatch');
});

it('refuses a tool that is not in the closed registry', function (string $profile): void {
    $response = Mcp::callTool(OAuth::token('writer', OAuth::READ)->accessToken, 'bookstack_users_delete', ['id' => 1], $profile);

    expect(Json::get($response->json(), 'error.message'))->toContain('bookstack_users_delete')->toContain('not found');
})->with('profiles');
