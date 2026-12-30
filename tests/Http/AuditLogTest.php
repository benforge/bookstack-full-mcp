<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\AuditLog;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\TokenSet;

it('keeps granted scopes when it asks for audit log access', function (string $scope, string $requested): void {
    $token = OAuth::issue('auditor', $scope)->accessToken;
    $before = AuditLog::read([]);
    $response = Mcp::callTool($token, 'bookstack_audit_log_list', []);
    expect($response->status)->toBe(403)
        ->and($response->json())->toBe(['error' => 'insufficient_scope'])
        ->and($response->header('WWW-Authenticate'))->toContain('error="insufficient_scope", scope="' . $requested . '"')
        ->and(AuditLog::read([]))->toBe($before);
})->with([
    [OAuth::READ, 'mcp:read mcp:admin'],
    [OAuth::WRITE, 'mcp:read mcp:write mcp:admin'],
    ['mcp:admin', 'mcp:admin mcp:read'],
]);

it('keeps admin access when asking for content writes', function (): void {
    $token = OAuth::issue('auditor', 'mcp:read mcp:admin')->accessToken;
    $response = Mcp::callTool($token, 'bookstack_pages_create', []);
    expect($response->status)->toBe(403)
        ->and($response->header('WWW-Authenticate'))->toContain('scope="mcp:read mcp:admin mcp:write"');
});

it('shows admin consent and keeps all three scopes on refresh', function (): void {
    $scope = 'mcp:read mcp:write mcp:admin';
    $code = OAuth::code('auditor', $scope);
    expect($code['consent'])->toContain('mcp:admin', 'audit log', 'IP addresses', 'email addresses', 'immediately');
    $tokens = TokenSet::from(OAuth::exchange($code['code'], $code['verifier'])->json());
    $next = TokenSet::from(OAuth::refresh($tokens->refreshToken)->json());
    expect($tokens->scope)->toBe($scope)
        ->and($next->scope)->toBe($scope);
});

it('tells the two risks of administrative access on the consent page only when the client asks for it', function (): void {
    $risks = ['give the Admin role to any account, including your own', 'lose its own right to manage accounts and roles'];
    expect(OAuth::code('auditor', 'mcp:read mcp:admin')['consent'])->toContain(...$risks);

    foreach (['mcp:read', 'mcp:read mcp:write'] as $scope) {
        $consent = OAuth::code('auditor', $scope)['consent'];
        expect($consent)->not->toContain($risks[0]);
        expect($consent)->not->toContain($risks[1]);
    }
});

it('cannot widen admin or content access on refresh', function (string $scope): void {
    $tokens = OAuth::issue('auditor', $scope);
    $response = OAuth::refresh($tokens->refreshToken, ['scope' => 'mcp:read mcp:write mcp:admin']);
    expect($response->status)->toBe(400)
        ->and(Json::get($response->json(), 'error'))->toBe('invalid_scope')
        ->and(TokenSet::from(OAuth::refresh($tokens->refreshToken)->json())->scope)->toBe($scope);
})->with([OAuth::WRITE, 'mcp:read mcp:admin']);

it('reads the same audit events as REST without changing the log', function (): void {
    $token = OAuth::issue('auditor', 'mcp:read mcp:admin')->accessToken;
    $before = AuditLog::read([]);
    $page = ['filter' => ['id:lt' => Json::int($before, 'data.4.id')], 'sort' => '-id', 'count' => 2, 'offset' => 1];
    foreach ([[], $page] as $query) {
        $rest = Fixtures::get()->nativeReadAs('auditor', 'audit-log?' . http_build_query($query));
        expect($rest->status)->toBe(200)
            ->and(Json::array($rest->json(), 'data'))->not->toBeEmpty();
        $result = Mcp::result(Mcp::callTool($token, 'bookstack_audit_log_list', $query));
        expect(Json::get($result, 'isError'))->toBeFalse()
            ->and(Json::get($result, 'structuredContent'))->toBe($rest->json())
            ->and(AuditLog::read([]))->toBe($before);
    }
});

function expectAuditRefusal(string $account, string $token): void
{
    $rest = Fixtures::get()->nativeReadAs($account, 'audit-log');
    expect($rest->status)->toBe(403);
    $before = AuditLog::read([]);
    $result = Mcp::result(Mcp::callTool($token, 'bookstack_audit_log_list', []));
    expect(Json::get($result, 'isError'))->toBeTrue()
        ->and(Json::get($result, 'structuredContent'))->toBeNull()
        ->and($result['content'])->toBe([['type' => 'text', 'text' => 'BookStack returned HTTP 403: ' . Json::string($rest->json(), 'error.message')]])
        ->and(AuditLog::read([]))->toBe($before);
}

it('matches the REST refusal for accounts without both audit permissions', function (string $account): void {
    expectAuditRefusal($account, OAuth::issue($account, 'mcp:read mcp:admin')->accessToken);
})->with(['writer', 'settings', 'reader']);

it('matches the REST refusal immediately after a permission is removed', function (string $removed): void {
    $fixtures = Fixtures::get();
    $token = OAuth::issue('auditor', 'mcp:read mcp:admin')->accessToken;
    $read = static fn (): array => Mcp::result(Mcp::callTool($token, 'bookstack_audit_log_list', []));
    expect(Json::get($read(), 'isError'))->toBeFalse();
    $path = 'roles/' . $fixtures->roleId('auditor');
    $permissions = Json::array($fixtures->nativeApi('GET', $path)->json(), 'permissions');

    try {
        $remaining = array_values(array_filter($permissions, static fn (mixed $permission): bool => $permission !== $removed));
        expect($fixtures->nativeApi('PUT', $path, ['permissions' => $remaining])->status)->toBe(200);
        expectAuditRefusal('auditor', $token);
    } finally {
        expect($fixtures->nativeApi('PUT', $path, ['permissions' => $permissions])->status)->toBe(200);
    }
})->with(['users-manage', 'settings-manage']);
