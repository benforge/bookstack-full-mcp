<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\ExpectedCatalog;
use BookStackFullMcp\Tests\Http\Support\AuditLog;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Installation;
use BookStackFullMcp\Tests\Http\Support\Http;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/**
 * Runs a check with the given disabled_tool_families in the settings of the
 * installed module, or without the key when the list is null. The settings
 * come back when the check ends.
 *
 * @param list<string>|null $families
 */
function withDisabledFamilies(?array $families, Closure $check): void
{
    $file = Installation::get()->dataPath() . '/settings.json';
    $original = (string) file_get_contents($file);
    $settings = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
    assert(is_array($settings));
    unset($settings['disabled_tool_families']);

    if ($families !== null) {
        $settings['disabled_tool_families'] = $families;
    }

    file_put_contents($file, json_encode($settings, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

    try {
        $check();
    } finally {
        file_put_contents($file, $original);
    }
}

/**
 * A token that only this file uses, so that no test of this file revokes the
 * tokens that OAuth::token() keeps. Each account and scope asks for it once.
 */
function familiesToken(string $user, string $scope): string
{
    /** @var array<string, string> $tokens */
    static $tokens = [];

    return $tokens[$user . ' ' . $scope] ??= OAuth::issue($user, $scope)->accessToken;
}

/**
 * @return array<string, array<array-key, mixed>> the listed tools by name
 */
function listedByName(string $token, string $profile): array
{
    $response = $profile === Mcp::MODERN ? Mcp::modern($token, 'tools/list') : Mcp::legacy($token, 'tools/list', [], $profile);
    $tools = [];

    foreach (Json::array(Mcp::result($response), 'tools') as $tool) {
        $tools[Json::string((array) $tool, 'name')] = (array) $tool;
    }

    return $tools;
}

/**
 * @return list<string>
 */
function toolsNotInFamilies(bool $write, bool $users): array
{
    $names = [];

    foreach (ExpectedCatalog::ENTRIES as $entry) {
        $disabled = ($write && $entry['scope'] === 'mcp:write') || ($users && str_contains($entry['route'], ' users'));

        if (!$disabled) {
            $names[] = $entry['tool'];
        }
    }

    return $names;
}

const FAMILY_PROFILES = [
    '2026-07-28 with server/discover' => [Mcp::MODERN],
    '2025-11-25 with initialize' => [Mcp::CURRENT],
    '2025-06-18 for Codex with initialize' => [Mcp::CODEX],
];

it('lists no tool of a disabled family and keeps the other tools with their schema', function (string $profile): void {
    $token = familiesToken('writer', OAuth::READ);
    $all = listedByName($token, $profile);
    $kept = [];

    withDisabledFamilies(['users', 'write'], function () use ($token, $profile, &$kept): void {
        $kept = listedByName($token, $profile);
    });

    $expected = toolsNotInFamilies(true, true);

    expect(count($all))->toBe(90)
        ->and(count($expected))->toBe(53)
        ->and(array_keys($kept))->toBe(array_values(array_filter(array_keys($all), static fn (string $name): bool => in_array($name, $expected, true))))
        ->and($kept)->toBe(array_intersect_key($all, $kept));
})->with(FAMILY_PROFILES);

it('lists every tool when the key is missing or the list is empty', function (bool $keyPresent): void {
    $token = familiesToken('writer', OAuth::READ);
    $names = [];

    withDisabledFamilies($keyPresent ? [] : null, function () use ($token, &$names): void {
        $names = array_keys(listedByName($token, Mcp::CURRENT));
    });

    expect($names)->toBe(array_column(ExpectedCatalog::ENTRIES, 'tool'));
})->with([
    'no key' => [false],
    'an empty list' => [true],
]);

/**
 * What BookStack and its audit log hold, for the comparison before and after
 * a refused call.
 *
 * @return array{array<array-key, mixed>, array<array-key, mixed>, array<array-key, mixed>}
 */
function familiesState(): array
{
    $fixtures = Fixtures::get();

    return [
        AuditLog::read([]),
        $fixtures->nativeApi('GET', 'pages?count=500&sort=id')->json(),
        $fixtures->nativeApi('GET', 'users?count=500&sort=id')->json(),
    ];
}

/**
 * The arguments of a call that would change BookStack if the module accepted it.
 *
 * @return array<string, mixed>
 */
function familiesArguments(string $tool): array
{
    return $tool === 'bookstack_pages_create'
        ? ['book_id' => Fixtures::get()->bookId(), 'name' => 'Disabled family page', 'markdown' => 'Text']
        : ['name' => 'Disabled Family', 'email' => 'disabled-family@example.test', 'password' => 'Disabled-family-1'];
}

it('refuses a call to a disabled tool before the scope, and leaves BookStack unchanged', function (string $scope, string $user, string $tool, string $family): void {
    $arguments = familiesArguments($tool);
    $token = familiesToken($user, $scope);
    $before = familiesState();
    $answers = [];

    withDisabledFamilies([$family], function () use ($token, $tool, $arguments, &$answers): void {
        foreach ([Mcp::MODERN, Mcp::CURRENT, Mcp::CODEX] as $profile) {
            $answers[] = Mcp::callTool($token, $tool, $arguments, $profile);
        }
    });

    foreach ($answers as $answer) {
        expect($answer->status)->toBe(400)
            ->and(Json::get($answer->json(), 'error.code'))->toBe(-32602)
            ->and(Json::get($answer->json(), 'error.message'))->toBe('Tool [' . $tool . '] is disabled on this BookStack instance.')
            ->and($answer->json())->not->toHaveKey('result');
    }

    expect(familiesState())->toBe($before);
})->with([
    'a write tool, with the write scope' => [OAuth::WRITE, 'writer', 'bookstack_pages_create', 'write'],
    'a write tool, without the write scope' => [OAuth::READ, 'writer', 'bookstack_pages_create', 'pages'],
    'an admin tool, with the admin scope' => ['mcp:read mcp:admin', 'auditor', 'bookstack_users_create', 'users'],
    'an admin tool, without the admin scope' => [OAuth::READ, 'auditor', 'bookstack_users_create', 'admin'],
]);

it('asks for the scope of a tool that its family leaves enabled', function (): void {
    $token = familiesToken('writer', OAuth::READ);
    $response = null;

    withDisabledFamilies(['users'], function () use ($token, &$response): void {
        $response = Mcp::callTool($token, 'bookstack_pages_create', familiesArguments('bookstack_pages_create'));
    });

    expect($response?->status)->toBe(403)
        ->and($response?->header('WWW-Authenticate'))->toContain('error="insufficient_scope", scope="mcp:read mcp:write"');
});

it('still calls an enabled tool and refuses an unknown tool as not found', function (): void {
    $token = familiesToken('writer', OAuth::READ);
    $page = Fixtures::get()->pageId('shared');
    $answers = [];

    withDisabledFamilies(['users', 'write'], function () use ($token, $page, &$answers): void {
        $answers = [
            Mcp::callTool($token, 'bookstack_pages_read', ['id' => $page]),
            Mcp::callTool($token, 'bookstack_widgets_delete', []),
        ];
    });

    expect(Json::get(Mcp::result($answers[0]), 'isError'))->toBeFalse()
        ->and(Json::get($answers[1]->json(), 'error.message'))->toBe('Tool [bookstack_widgets_delete] not found.');
});

/**
 * What BookStack and its audit log hold, each read checked with HTTP 200.
 *
 * @return array{array<array-key, mixed>, array<array-key, mixed>, array<array-key, mixed>}
 */
function familiesCheckedState(): array
{
    $fixtures = Fixtures::get();
    $pages = $fixtures->nativeApi('GET', 'pages?count=500&sort=id');
    $users = $fixtures->nativeApi('GET', 'users?count=500&sort=id');

    expect($pages->status)->toBe(200)
        ->and($users->status)->toBe(200);

    return [AuditLog::read([]), $pages->json(), $users->json()];
}

it('refuses a call to a disabled tool by its name, with a token that has the write scope only', function (string $tool, string $family): void {
    $arguments = $tool === 'bookstack_pages_export_pdf' ? ['id' => Fixtures::get()->pageId('shared')] : familiesArguments($tool);
    $token = familiesToken('writer', 'mcp:write');
    $before = familiesCheckedState();
    $answers = [];

    withDisabledFamilies([$family, 'write'], function () use ($token, $tool, $arguments, &$answers): void {
        foreach ([Mcp::MODERN, Mcp::CURRENT, Mcp::CODEX] as $profile) {
            $answers[] = Mcp::callTool($token, $tool, $arguments, $profile);
        }
    });

    foreach ($answers as $answer) {
        expect($answer->status)->toBe(400)
            ->and(Json::get($answer->json(), 'error.code'))->toBe(-32602)
            ->and(Json::get($answer->json(), 'error.message'))->toBe('Tool [' . $tool . '] is disabled on this BookStack instance.')
            ->and($answer->header('WWW-Authenticate'))->toBeNull()
            ->and($answer->json())->not->toHaveKey('result');
    }

    expect(familiesCheckedState())->toBe($before);
})->with([
    'a write tool of the pages family' => ['bookstack_pages_create', 'users'],
    'a tool of the users family' => ['bookstack_users_create', 'users'],
    'a read tool of a disabled family' => ['bookstack_pages_export_pdf', 'pages'],
]);

it('still asks a token with the write scope only for the read scope, when the call is not for a disabled tool', function (string $method, ?string $tool): void {
    $token = familiesToken('writer', 'mcp:write');
    $params = $tool === null ? [] : ['name' => $tool, 'arguments' => (object) []];
    $response = null;

    withDisabledFamilies(['users'], function () use ($token, $method, $params, &$response): void {
        $response = Mcp::legacy($token, $method, $params);
    });

    expect($response?->status)->toBe(403)
        ->and($response?->header('WWW-Authenticate'))->toContain('error="insufficient_scope", scope="mcp:write mcp:read"');
})->with([
    'an active read tool' => ['tools/call', 'bookstack_pages_read'],
    'an active write tool' => ['tools/call', 'bookstack_pages_create'],
    'the tool list' => ['tools/list', null],
    'an unknown tool' => ['tools/call', 'bookstack_widgets_delete'],
]);

it('asks for the read scope when a batch holds a message that is not a call to a disabled tool', function (bool $withCall, bool $withList): void {
    $token = familiesToken('writer', 'mcp:write');
    $messages = [];

    if ($withCall) {
        $messages[] = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'bookstack_users_create', 'arguments' => (object) []]];
    }

    if ($withList) {
        $messages[] = ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'];
    }

    $response = null;

    withDisabledFamilies(['users'], function () use ($token, $messages, &$response): void {
        $response = Http::json('POST', Mcp::url(), $messages, ['MCP-Protocol-Version' => Mcp::CODEX, 'Authorization' => 'Bearer ' . $token]);
    });

    expect($response?->status)->toBe(403)
        ->and($response?->header('WWW-Authenticate'))->toContain('error="insufficient_scope", scope="mcp:write mcp:read"');
})->with([
    'a disabled call and a tool list' => [true, true],
    'a tool list only' => [false, true],
    'an empty batch' => [false, false],
]);

it('asks for the read scope when a batch holds only calls to disabled tools, as a list or as an object', function (bool $asObject): void {
    $token = familiesToken('writer', 'mcp:write');
    $calls = [
        json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'bookstack_users_create', 'arguments' => familiesArguments('bookstack_users_create')]], JSON_THROW_ON_ERROR),
        json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'bookstack_pages_create', 'arguments' => familiesArguments('bookstack_pages_create')]], JSON_THROW_ON_ERROR),
    ];
    $body = $asObject ? '{"0":' . $calls[0] . ',"1":' . $calls[1] . '}' : '[' . implode(',', $calls) . ']';
    $before = familiesCheckedState();
    $response = null;

    withDisabledFamilies(['users', 'write'], function () use ($token, $body, &$response): void {
        $response = Http::send('POST', Mcp::url(), [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'MCP-Protocol-Version' => Mcp::CODEX,
            'Authorization' => 'Bearer ' . $token,
        ], $body);
    });

    expect($response?->status)->toBe(403)
        ->and($response?->header('WWW-Authenticate'))->toContain('error="insufficient_scope", scope="mcp:write mcp:read"')
        ->and(familiesCheckedState())->toBe($before);
})->with([
    'a list of two calls' => [false],
    'an object with the keys 0 and 1' => [true],
]);
