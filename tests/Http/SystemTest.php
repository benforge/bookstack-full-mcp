<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\AuditLog;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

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
    $fixtures = Fixtures::get();
    $role = 'roles/' . $fixtures->roleId('userdenied');
    $permissions = Json::array($fixtures->nativeApi('GET', $role)->json(), 'permissions');
    $token = OAuth::issue('userdenied', OAuth::READ)->accessToken;
    expect($permissions)->toContain('access-api')
        ->and(Json::get(Mcp::result(Mcp::callTool($token, $tool, [])), 'isError'))->toBeFalse();

    try {
        $others = array_values(array_filter($permissions, static fn (mixed $permission): bool => $permission !== 'access-api'));
        expect($fixtures->nativeApi('PUT', $role, ['permissions' => $others])->status)->toBe(200);
        $rest = $fixtures->nativeReadAs('userdenied', $path);
        $before = AuditLog::read([]);
        $response = Mcp::callTool($token, $tool, []);

        expect($rest->status)->toBe(403)
            ->and($response->status)->toBe($rest->status)
            ->and($response->json())->not->toHaveKey('result')
            ->and($response->body)->not->toContain('instance_id')
            ->and($response->body)->not->toContain('getting-started')
            ->and(AuditLog::read([]))->toBe($before);
    } finally {
        expect($fixtures->nativeApi('PUT', $role, ['permissions' => $permissions])->status)->toBe(200);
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
