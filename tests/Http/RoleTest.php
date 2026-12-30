<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

function roleToken(string $account = 'rolemanager'): string
{
    return OAuth::issue($account, 'mcp:read mcp:admin')->accessToken;
}

/**
 * @param array<string, mixed> $arguments
 * @return array<array-key, mixed>
 */
function roleResult(string $token, string $action, array $arguments): array
{
    $result = Mcp::result(Mcp::callTool($token, 'bookstack_roles_' . $action, $arguments));
    expect(Json::get($result, 'isError'))->toBeFalse();

    return Json::array($result, 'structuredContent');
}

/** @return array<array-key, mixed> */
function readRole(int $id): array
{
    $response = Fixtures::get()->nativeReadAs('rolemanager', 'roles/' . $id);
    expect($response->status)->toBe(200);

    return $response->json();
}

/** @param array<string, mixed> $args */
function expectRoleRefusal(string $token, string $tool, array $args, HttpResponse $rest, int $status): void
{
    expect($rest->status)->toBe($status);
    $result = Mcp::result(Mcp::callTool($token, $tool, $args));
    expect(Json::get($result, 'isError'))->toBeTrue()
        ->and(Json::get($result, 'structuredContent'))->toBeNull()
        ->and($result['content'])->toBe([['type' => 'text', 'text' => "BookStack returned HTTP $status: " . Json::string($rest->json(), 'error.message') . $rest->validationDetails()]]);
}

/** @return array<string, array{string, array{id?: int, display_name?: string, description?: string}}> */
function roleCalls(int $id): array
{
    return [
        'list' => ['GET', []],
        'read' => ['GET', ['id' => $id]],
        'create' => ['POST', ['display_name' => 'Refused role']],
        'update' => ['PUT', ['id' => $id, 'description' => 'Refused change']],
        'delete' => ['DELETE', ['id' => $id]],
    ];
}

it('lists and reads the same roles and members as REST', function (): void {
    $fixtures = Fixtures::get();
    $token = roleToken();
    $id = $fixtures->roleId('rolemember');
    $query = ['count' => 1, 'sort' => 'display_name', 'filter' => ['display_name' => 'HTTP Role Member']];
    $rest = $fixtures->nativeReadAs('rolemanager', 'roles?' . http_build_query($query));
    expect($rest->status)->toBe(200)
        ->and(Json::int($rest->json(), 'data.0.id'))->toBe($id)
        ->and(roleResult($token, 'list', $query))->toBe($rest->json());
    $role = roleResult($token, 'read', ['id' => $id]);
    expect($role)->toBe(readRole($id))
        ->and(Json::int($role, 'users.0.id'))->toBe($fixtures->userId('rolemember'));
});

/**
 * @param array<array-key, mixed> $role
 * @return array<array-key, mixed>
 */
function roleFields(array $role): array
{
    unset($role['id'], $role['created_at'], $role['updated_at']);

    return $role;
}

/** @param array<array-key, mixed> $role */
function expectStoredRole(array $role, HttpResponse $rest): void
{
    expect($rest->status)->toBe(200)
        ->and(roleFields($role))->toEqual(roleFields($rest->json()))
        ->and(roleFields(readRole(Json::int($role, 'id'))))->toEqual(roleFields(readRole(Json::int($rest->json(), 'id'))));
}

it('creates, replaces and clears role permissions and deletes the role like REST', function (): void {
    $fixtures = Fixtures::get();
    $token = roleToken();
    $fields = ['display_name' => 'Temporary role', 'description' => 'Support', 'external_auth_id' => 'support', 'mfa_enforced' => true, 'permissions' => ['book-view-all']];
    $role = roleResult($token, 'create', $fields);
    $rest = $fixtures->nativeAs('rolemanager', 'POST', 'roles', $fields);
    expectStoredRole($role, $rest);
    $id = Json::int($role, 'id');
    $path = 'roles/' . Json::int($rest->json(), 'id');

    foreach ([['access-api', 'unknown-right'], []] as $permissions) {
        $change = ['permissions' => $permissions, 'mfa_enforced' => false];
        $updated = roleResult($token, 'update', ['id' => $id] + $change);
        expectStoredRole($updated, $fixtures->nativeAs('rolemanager', 'PUT', $path, $change));
        expect(readRole($id)['permissions'])->toBe($permissions === [] ? [] : ['access-api']);
    }

    $deleted = Mcp::result(Mcp::callTool($token, 'bookstack_roles_delete', ['id' => $id]));
    $native = $fixtures->nativeAs('rolemanager', 'DELETE', $path);
    expect([$native->status, $native->body])->toBe([204, ''])
        ->and(Json::get($deleted, 'isError'))->toBeFalse()
        ->and(Json::string($deleted, 'content.0.text'))->toBe('Done.')
        ->and(Json::get($deleted, 'structuredContent'))->toBeNull()
        ->and($fixtures->nativeReadAs('rolemanager', 'roles/' . $id)->status)->toBe(404)
        ->and($fixtures->nativeReadAs('rolemanager', $path)->status)->toBe(404);
});

it('attributes each role action to the same account as REST in the audit tool', function (): void {
    $fixtures = Fixtures::get();
    $token = roleToken();
    $fields = ['display_name' => 'Role audit'];
    $id = Json::int(roleResult($token, 'create', $fields), 'id');
    $nativeId = Json::int($fixtures->nativeAs('rolemanager', 'POST', 'roles', $fields)->json(), 'id');
    $change = ['description' => 'Changed'];
    roleResult($token, 'update', ['id' => $id] + $change);
    expect($fixtures->nativeAs('rolemanager', 'PUT', 'roles/' . $nativeId, $change)->status)->toBe(200);
    expect(Json::get(Mcp::result(Mcp::callTool($token, 'bookstack_roles_delete', ['id' => $id])), 'isError'))->toBeFalse();
    expect($fixtures->nativeAs('rolemanager', 'DELETE', 'roles/' . $nativeId)->status)->toBe(204);

    foreach ([$id, $nativeId] as $roleId) {
        // BookStack stores the role ID and name in detail. Only content has a loggable_id.
        $query = ['filter' => ['detail' => "($roleId) Role audit"], 'sort' => 'id'];
        $log = Mcp::result(Mcp::callTool($token, 'bookstack_audit_log_list', $query));
        $events = Json::array($log, 'structuredContent.data');
        expect(array_column($events, 'type'))->toBe(['role_create', 'role_update', 'role_delete'])
            ->and(array_column($events, 'user_id'))->toBe(array_fill(0, 3, $fixtures->userId('rolemanager')));
    }
});

it('keeps protected roles intact on the same deletion errors as REST', function (string $name): void {
    $fixtures = Fixtures::get();
    $previous = Database::rows('settings', ['setting_key' => 'registration-role'])[0]['value'] ?? null;
    $id = $name === 'registration' ? $fixtures->roleId('rolemember') : Json::int(Database::rows('roles', ['system_name' => $name]), '0.id');
    if ($name === 'registration') {
        Database::setting('registration-role', (string) $id);
    }

    try {
        $before = readRole($id);
        $rest = $fixtures->nativeAs('rolemanager', 'DELETE', 'roles/' . $id);
        expectRoleRefusal(roleToken(), 'bookstack_roles_delete', ['id' => $id], $rest, 500);
        expect(readRole($id))->toBe($before);
    } finally {
        if ($name === 'registration') {
            Database::setting('registration-role', is_string($previous) ? $previous : null);
        }
    }
})->with(['admin', 'public', 'registration']);

it('keeps all five core Admin permissions when the request omits only those permissions', function (): void {
    $id = Json::int(Database::rows('roles', ['system_name' => 'admin']), '0.id');
    $before = readRole($id);
    $core = ['users-manage', 'user-roles-manage', 'settings-manage', 'restrictions-manage-all', 'restrictions-manage-own'];
    $permissions = array_filter(Json::array($before, 'permissions'), is_string(...));
    expect($permissions)->toContain(...$core);
    $change = ['permissions' => array_values(array_diff($permissions, $core))];
    $result = roleResult(roleToken(), 'update', ['id' => $id] + $change);
    expect(readRole($id))->toBe($before);
    $rest = Fixtures::get()->nativeAs('rolemanager', 'PUT', 'roles/' . $id, $change);
    expect($rest->status)->toBe(200)
        ->and($result)->toBe($rest->json())
        ->and(readRole($id))->toBe($before);
});

it('returns the REST validation error without saving a short role name', function (): void {
    $fixtures = Fixtures::get();
    $before = Database::rows('roles');
    $args = ['display_name' => 'ab'];
    $rest = $fixtures->nativeAs('rolemanager', 'POST', 'roles', $args);
    expectRoleRefusal(roleToken(), 'bookstack_roles_create', $args, $rest, 422);
    expect(Database::rows('roles'))->toBe($before);
});

it('requires administrative scope before each role operation', function (string $scope): void {
    $fixtures = Fixtures::get();
    $token = OAuth::issue('rolemanager', $scope)->accessToken;
    $before = Database::rows('roles');
    foreach (roleCalls($fixtures->roleId('rolemember')) as $action => [, $args]) {
        $response = Mcp::callTool($token, 'bookstack_roles_' . $action, $args);
        expect($response->status)->toBe(403)
            ->and($response->json())->toBe(['error' => 'insufficient_scope'])
            ->and($response->header('WWW-Authenticate'))->toContain('scope="' . $scope . ' mcp:admin"');
    }

    expect(Database::rows('roles'))->toBe($before);
})->with([OAuth::READ, OAuth::WRITE]);

it('returns only the REST refusal for each operation without Manage roles', function (): void {
    $fixtures = Fixtures::get();
    $token = roleToken('rolemember');
    $before = Database::rows('roles');
    foreach (roleCalls($fixtures->roleId('rolemanager')) as $action => [$method, $args]) {
        $path = isset($args['id']) ? 'roles/' . $args['id'] : 'roles';
        $body = $args;
        unset($body['id']);
        $rest = $fixtures->nativeAs('rolemember', $method, $path, $body);
        expectRoleRefusal($token, 'bookstack_roles_' . $action, $args, $rest, 403);
    }

    expect(Database::rows('roles'))->toBe($before);
});

it('rechecks the same token after the manager loses role access', function (string $via): void {
    $fixtures = Fixtures::get();
    $token = roleToken();
    $id = $fixtures->roleId('rolemanager');
    $role = roleResult($token, 'read', ['id' => $id]);
    $permissions = array_filter(Json::array($role, 'permissions'), is_string(...));
    $change = ['permissions' => array_values(array_diff($permissions, ['user-roles-manage']))];
    try {
        if ($via === 'REST') {
            expect($fixtures->nativeApi('PUT', 'roles/' . $id, $change)->status)->toBe(200);
        } else {
            roleResult($token, 'update', ['id' => $id] + $change);
        }

        $rest = $fixtures->nativeReadAs('rolemanager', 'roles/' . $id);
        expectRoleRefusal($token, 'bookstack_roles_read', ['id' => $id], $rest, 403);
    } finally {
        expect($fixtures->nativeApi('PUT', 'roles/' . $id, ['permissions' => $permissions])->status)->toBe(200);
    }
})->with(['REST', 'MCP']);

it('removes and restores book access on the next request of a role member', function (): void {
    $fixtures = Fixtures::get();
    $manager = roleToken();
    $member = OAuth::issue('rolemember', OAuth::READ)->accessToken;
    $id = $fixtures->roleId('rolemember');
    $original = Json::array(readRole($id), 'permissions');
    $book = $fixtures->bookId();
    $path = 'books/' . $book;
    $read = static fn (): array => Mcp::result(Mcp::callTool($member, 'bookstack_books_read', ['id' => $book]));
    try {
        expect(Json::array($read(), 'structuredContent'))->toBe($fixtures->nativeReadAs('rolemember', $path)->json());
        roleResult($manager, 'update', ['id' => $id, 'permissions' => ['access-api']]);
        $rest = $fixtures->nativeReadAs('rolemember', $path);
        expectRoleRefusal($member, 'bookstack_books_read', ['id' => $book], $rest, 404);
        roleResult($manager, 'update', ['id' => $id, 'permissions' => $original]);
        $rest = $fixtures->nativeReadAs('rolemember', $path);
        expect($rest->status)->toBe(200)
            ->and(Json::array($read(), 'structuredContent'))->toBe($rest->json());
    } finally {
        expect($fixtures->nativeApi('PUT', 'roles/' . $id, ['permissions' => $original])->status)->toBe(200);
    }
});

it('removes membership and content permissions when deleting a role', function (): void {
    $fixtures = Fixtures::get();
    $token = roleToken();
    $role = $fixtures->nativeApi('POST', 'roles', ['display_name' => 'Temporary access']);
    $id = Json::int($role->json(), 'id');
    $user = 'users/' . $fixtures->userId('rolemember');
    $member = $fixtures->roleId('rolemember');
    $book = $fixtures->nativeApi('POST', 'books', ['name' => 'Role deletion']);
    $path = 'content-permissions/book/' . Json::int($book->json(), 'id');
    $permission = ['role_id' => $id, 'view' => true, 'create' => false, 'update' => false, 'delete' => false];
    try {
        expect($fixtures->nativeApi('PUT', $user, ['roles' => [$member, $id]])->status)->toBe(200)
            ->and($fixtures->nativeApi('PUT', $path, ['role_permissions' => [$permission]])->status)->toBe(200);
        $where = ['role_id' => $id];
        expect(Database::rows('role_user', $where))->toHaveCount(1)
            ->and(Database::rows('entity_permissions', $where))->toHaveCount(1);
        $result = Mcp::result(Mcp::callTool($token, 'bookstack_roles_delete', ['id' => $id]));
        expect(Json::get($result, 'isError'))->toBeFalse()
            ->and(Database::rows('role_user', $where))->toBe([])
            ->and(Database::rows('entity_permissions', $where))->toBe([]);
    } finally {
        $fixtures->nativeApi('DELETE', 'books/' . Json::int($book->json(), 'id'));
        if (Database::rows('roles', ['id' => $id]) !== []) {
            $fixtures->nativeApi('DELETE', 'roles/' . $id);
        }
    }
});
