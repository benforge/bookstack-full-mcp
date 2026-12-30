<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\AuditLog;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/**
 * Gives the role of the "revocable" account its seeded rights minus the removed ones.
 *
 * @param list<string> $removed
 */
function systemRevocableRights(array $removed = []): int
{
    $fixtures = Fixtures::get();

    return $fixtures->nativeApi('PUT', 'roles/' . $fixtures->roleId('revocable'), [
        'permissions' => array_values(array_diff($fixtures->contentPermissions(), $removed)),
    ])->status;
}

it('reads the same instance details as REST without changing BookStack', function (): void {
    $token = OAuth::issue('reader', OAuth::READ)->accessToken;
    $before = AuditLog::read([]);
    $rest = Fixtures::get()->nativeReadAs('reader', 'system');
    $result = Mcp::result(Mcp::callTool($token, 'bookstack_system_read', []));

    expect($rest->status)->toBe(200)
        ->and(array_keys($rest->json()))->toBe(['version', 'instance_id', 'app_name', 'app_logo', 'base_url'])
        ->and(Json::get($result, 'isError'))->toBeFalse()
        ->and(Json::get($result, 'structuredContent'))->toBe($rest->json())
        ->and(AuditLog::read([]))->toBe($before);
});

it('reads the same complete API documentation as REST without changing BookStack', function (): void {
    $token = OAuth::issue('reader', OAuth::READ)->accessToken;
    $before = AuditLog::read([]);
    $rest = Fixtures::get()->nativeReadAs('reader', 'docs.json');
    $result = Mcp::result(Mcp::callTool($token, 'bookstack_api_docs_read', []));

    expect($rest->status)->toBe(200)
        ->and($rest->json())->not->toBeEmpty()
        ->and(Json::get($result, 'isError'))->toBeFalse()
        ->and(Json::get($result, 'structuredContent'))->toBe($rest->json())
        ->and(AuditLog::read([]))->toBe($before);
});

it('gives no data after the account loses API access, as REST refuses it', function (string $tool, string $path): void {
    $token = OAuth::issue('revocable', OAuth::READ)->accessToken;
    expect(systemRevocableRights())->toBe(200)
        ->and(Json::get(Mcp::result(Mcp::callTool($token, $tool, [])), 'isError'))->toBeFalse();

    try {
        expect(systemRevocableRights(['access-api']))->toBe(200);
        $rest = Fixtures::get()->nativeReadAs('revocable', $path);
        $before = AuditLog::read([]);
        $response = Mcp::callTool($token, $tool, []);

        expect($rest->status)->toBe(403)
            ->and($response->status)->toBe($rest->status)
            ->and($response->json())->not->toHaveKey('result')
            ->and($response->body)->not->toContain('instance_id', 'getting-started')
            ->and(AuditLog::read([]))->toBe($before);
    } finally {
        expect(systemRevocableRights())->toBe(200);
    }
})->with([
    ['bookstack_system_read', 'system'],
    ['bookstack_api_docs_read', 'docs.json'],
]);

it('refuses an argument before BookStack', function (string $tool): void {
    $token = OAuth::issue('reader', OAuth::READ)->accessToken;
    $result = Mcp::result(Mcp::callTool($token, $tool, ['unexpected' => true]));

    expect(Json::get($result, 'isError'))->toBeTrue()
        ->and(Json::string($result, 'content.0.text'))->toBe('The tool has no "unexpected" argument.');
})->with(['bookstack_system_read', 'bookstack_api_docs_read']);
