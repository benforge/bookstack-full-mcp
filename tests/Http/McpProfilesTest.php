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
    'bookstack_pages_list' => ['readOnlyHint' => true, 'destructiveHint' => false],
    'bookstack_pages_read' => ['readOnlyHint' => true, 'destructiveHint' => false],
    'bookstack_search' => ['readOnlyHint' => true, 'destructiveHint' => false],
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
    $native = $fixtures->nativeReadAs('writer', 'pages/' . $page);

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
        ->and($native->status)->toBe(200)
        ->and(Json::get($call->json(), 'result.structuredContent'))->toBe($native->json());
})->with('profiles');

/**
 * Sends a request with the method and the parameters of a profile.
 *
 * @param array<string, mixed> $params
 */
function httpRequest(string $token, string $method, array $params, string $profile): HttpResponse
{
    return $profile === Mcp::MODERN
        ? Mcp::modern($token, $method, $params)
        : Mcp::legacy($token, $method, $params, $profile);
}

it('declares only the tools capability and refuses the methods of the other capabilities', function (string $profile): void {
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $negotiation = httpNegotiate($token, $profile);
    httpInitialized($token, $profile);

    expect($negotiation->status)->toBe(200)
        ->and(array_keys(Json::array($negotiation->json(), 'result.capabilities')))->toBe(['tools']);

    // The methods of the prompts, resources and completions capabilities, which the module does not declare.
    $undeclared = [
        'prompts/list' => [],
        'prompts/get' => ['name' => 'any_prompt'],
        'resources/list' => [],
        'resources/read' => ['uri' => 'file:///any'],
        'resources/templates/list' => [],
        'completion/complete' => [
            'ref' => ['type' => 'ref/prompt', 'name' => 'any_prompt'],
            'argument' => ['name' => 'any', 'value' => ''],
        ],
    ];

    $answers = [];
    foreach ($undeclared as $method => $params) {
        $response = httpRequest($token, $method, $params, $profile);
        $answers[$method] = [Json::get($response->json(), 'error.code'), Json::get($response->json(), 'result')];
    }

    // JSON-RPC "Method not found", with no result.
    expect($answers)->toBe(array_fill_keys(array_keys($undeclared), [-32601, null]));

    // The tools methods stay available.
    expect(Json::array(httpListTools($token, $profile)->json(), 'result.tools'))->toHaveCount(count(HTTP_EXPECTED_TOOLS));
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

it('publishes the same closed read schemas in each profile', function (string $profile): void {
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $list = httpListTools($token, $profile);
    expect($list->status)->toBe(200);

    $schemas = [];
    foreach (Json::array($list->json(), 'result.tools') as $tool) {
        expect($tool)->toBeArray();
        if (is_array($tool)) {
            $schemas[Json::string($tool, 'name')] = Json::array($tool, 'inputSchema');
        }
    }

    $expected = [
        'bookstack_pages_list' => [['count' => 'integer', 'offset' => 'integer', 'sort' => 'string', 'filter' => 'object'], []],
        'bookstack_pages_read' => [['id' => 'integer'], ['id']],
        'bookstack_search' => [['query' => 'string', 'page' => 'integer', 'count' => 'integer'], ['query']],
    ];

    foreach ($expected as $name => [$properties, $required]) {
        $schema = $schemas[$name] ?? [];
        expect($schema['type'] ?? null)->toBe('object')
            ->and($schema['additionalProperties'] ?? null)->toBeFalse()
            ->and($schema['required'] ?? [])->toBe($required)
            ->and(array_map(
                static fn (mixed $property): mixed => is_array($property) ? ($property['type'] ?? null) : null,
                Json::array($schema, 'properties'),
            ))->toBe($properties);
    }

    $filter = Json::array($schemas['bookstack_pages_list'] ?? [], 'properties.filter');
    expect($filter['minProperties'] ?? null)->toBe(1)
        ->and(Json::get($filter, 'additionalProperties.type'))->toBe(['string', 'number', 'boolean']);
})->with('profiles');

it('matches a filtered page list with sort, count and offset for both accounts', function (string $profile): void {
    $fixtures = Fixtures::get();
    $arguments = [
        'count' => 1,
        'offset' => 0,
        'sort' => '-id',
        'filter' => ['book_id' => $fixtures->bookId(), 'name:like' => ' %test page '],
    ];

    foreach (['writer' => 'writer_only', 'second' => 'shared'] as $account => $firstPage) {
        $token = OAuth::token($account, OAuth::READ)->accessToken;
        foreach ([0, 1] as $offset) {
            $arguments['offset'] = $offset;
            $native = $fixtures->nativeReadAs($account, 'pages?' . http_build_query($arguments));
            $mcp = Mcp::callTool($token, 'bookstack_pages_list', $arguments, $profile);
            $expectedPage = $offset === 0 ? $firstPage : ($account === 'writer' ? 'shared' : null);

            expect($native->status)->toBe(200)
                ->and(Json::get($native->json(), 'total'))->toBe($account === 'writer' ? 2 : 1)
                ->and(Json::get($native->json(), 'data.0.id'))->toBe($expectedPage === null ? null : $fixtures->pageId($expectedPage))
                ->and(Json::array($native->json(), 'data'))->toHaveCount($expectedPage === null ? 0 : 1)
                ->and($mcp->status)->toBe(200)
                ->and(Json::get($mcp->json(), 'result.isError'))->toBeFalse()
                ->and(Json::get($mcp->json(), 'result.structuredContent'))->toBe($native->json());
        }
    }
})->with('profiles');

it('matches a filtered search and a page read at the same rights', function (string $profile): void {
    $fixtures = Fixtures::get();
    $page = $fixtures->pageId('writer_only');
    $arguments = ['query' => ' {type:page} {in_name:Writer only test page} ', 'count' => 1];

    foreach (['writer', 'second', 'writer'] as $account) {
        $token = OAuth::token($account, OAuth::READ)->accessToken;
        $nativeRead = $fixtures->nativeReadAs($account, 'pages/' . $page);
        $read = Mcp::callTool($token, 'bookstack_pages_read', ['id' => $page], $profile);
        $visible = $account === 'writer';

        expect($nativeRead->status)->toBe($visible ? 200 : 404)
            ->and($read->status)->toBe(200)
            ->and(Json::get($read->json(), 'result.isError'))->toBe(!$visible);

        if ($visible) {
            expect(Json::get($read->json(), 'result.structuredContent'))->toBe($nativeRead->json());
        } else {
            expect(Json::string($read->json(), 'result.content.0.text'))->toContain('BookStack returned HTTP 404')
                ->and(Json::get($read->json(), 'result.structuredContent'))->toBeNull();
        }

        foreach ([1, 2] as $number) {
            $arguments['page'] = $number;
            $native = $fixtures->nativeReadAs($account, 'search?' . http_build_query($arguments));
            $mcp = Mcp::callTool($token, 'bookstack_search', $arguments, $profile);

            expect($native->status)->toBe(200)
                ->and(Json::get($native->json(), 'total'))->toBe($visible ? 1 : 0)
                ->and(Json::get($native->json(), 'data.0.id'))->toBe($visible && $number === 1 ? $page : null)
                ->and($mcp->status)->toBe(200)
                ->and(Json::get($mcp->json(), 'result.isError'))->toBeFalse()
                ->and(Json::get($mcp->json(), 'result.structuredContent'))->toBe($native->json());
        }
    }
})->with('profiles');

it('refuses undeclared arguments and incorrect types in each profile', function (string $profile): void {
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $cases = [
        ['bookstack_pages_read', ['id' => 1, 'count' => 1], 'no "count" argument'],
        ['bookstack_pages_read', ['id' => '1'], 'must be of type integer'],
        ['bookstack_pages_list', ['page' => 1], 'no "page" argument'],
        ['bookstack_pages_list', ['offset' => '1'], 'must be of type integer'],
        ['bookstack_pages_list', ['filter' => ['name' => ['nested']]], 'must be of type object'],
        ['bookstack_pages_list', ['filter' => []], 'must be of type object'],
        ['bookstack_pages_list', ['filter' => ['list']], 'must be of type object'],
        ['bookstack_search', ['query' => 'test', 'sort' => 'id'], 'no "sort" argument'],
        ['bookstack_search', ['query' => 1], 'must be of type string'],
        ['bookstack_search', [], '"query" argument is required'],
    ];

    foreach ($cases as [$name, $arguments, $message]) {
        $response = Mcp::callTool($token, $name, $arguments, $profile);
        expect($response->status)->toBe(200)
            ->and(Json::get($response->json(), 'result.isError'))->toBeTrue()
            ->and(Json::string($response->json(), 'result.content.0.text'))->toContain($message);
    }
})->with('profiles');
