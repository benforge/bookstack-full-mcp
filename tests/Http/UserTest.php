<?php

declare(strict_types=1);

use BookStackFullMcp\Mcp\Catalog;
use BookStackFullMcp\Tests\Http\Support\Accounts;
use BookStackFullMcp\Tests\Http\Support\AuditLog;
use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\LogLines;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

const ACCOUNT_EMAIL = 'account-cycle@example.test';

/** @return array<string, mixed> */
function accountNew(string $email = ACCOUNT_EMAIL, string $name = 'Account Cycle'): array
{
    return [
        'name' => $name,
        'email' => $email,
        'external_auth_id' => 'cycle-ext',
        'language' => 'fr',
        'password' => 'Cycle-password-1',
        'roles' => [Fixtures::get()->roleId('reader')],
        'send_invite' => false,
    ];
}

/**
 * The create, read and list steps of the cycle.
 *
 * @param Closure(string, array<string, mixed>=): array{int, array<array-key, mixed>} $call
 * @param array<string, mixed> $log
 */
function accountCreated(Closure $call, array &$log): int
{
    $log['list before'] = Accounts::entry($call('list', ['filter' => ['email' => ACCOUNT_EMAIL]]));
    $created = $call('create', accountNew());
    $id = Json::int($created[1], 'id');
    $log['create'] = Accounts::entry($created);
    $log['read'] = Accounts::entry($call('read', ['id' => $id]));
    $log['list'] = Accounts::entry($call('list', ['filter' => ['email' => ACCOUNT_EMAIL]]));
    $log['state created'] = Accounts::state($id, 'Cycle-password-1');

    return $id;
}

/**
 * A page that the account owns, so that a deletion shows where the content goes.
 */
function accountPage(): int
{
    $fixtures = Fixtures::get();
    $page = $fixtures->nativeApi('POST', 'pages', ['book_id' => $fixtures->bookId(), 'name' => 'Account cycle page', 'html' => '<p>Owned by a test account.</p>']);

    return Json::int($page->json(), 'id');
}

function accountCleanUp(int $page, int $id): void
{
    $fixtures = Fixtures::get();
    $fixtures->nativeApi('DELETE', 'pages/' . $page);
    if ($id !== 0 && $fixtures->nativeApi('GET', 'users/' . $id)->status === 200) {
        $fixtures->nativeApi('DELETE', 'users/' . $id);
    }
}

/**
 * Runs the whole cycle of an account as one caller, and records each answer
 * and the state of BookStack after it.
 *
 * @return array<string, mixed>
 */
function accountCycle(string $via, bool $migrate): array
{
    $fixtures = Fixtures::get();
    $call = Accounts::caller($via, 'usermanager');
    $page = accountPage();
    $id = 0;
    $log = [];

    try {
        $id = accountCreated($call, $log);
        expect($fixtures->nativeApi('PUT', 'content-permissions/page/' . $page, ['owner_id' => $id])->status)->toBe(200);
        $log['update'] = Accounts::entry($call('update', ['id' => $id, 'name' => 'Account Renamed', 'email' => 'account-renamed@example.test', 'external_auth_id' => 'renamed-ext', 'language' => 'de', 'password' => 'Renamed-password-2', 'roles' => [$fixtures->roleId('reviewer')]]));
        $log['state updated'] = Accounts::state($id, 'Renamed-password-2');
        $log['delete'] = Accounts::entry($call('delete', ['id' => $id] + ($migrate ? ['migrate_ownership_id' => Accounts::idOf('admin@admin.com')] : [])));
        $log['state deleted'] = Accounts::state($id, null);
        $owner = Json::get($fixtures->nativeApi('GET', 'content-permissions/page/' . $page)->json(), 'owner.id');
        $log['owner of the page'] = $owner === $id ? '<deleted account>' : $owner;
    } finally {
        accountCleanUp($page, $id);
    }

    return $log;
}

it('lists, creates, reads, updates and deletes an account as REST does for the same account', function (bool $migrate): void {
    $rest = accountCycle('rest', $migrate);
    $mcp = accountCycle('mcp', $migrate);

    $statuses = array_map(static fn (string $step): mixed => Json::get($rest, $step . '.0'), ['list before', 'create', 'read', 'list', 'update', 'delete']);
    expect($statuses)->toBe([200, 200, 200, 200, 200, 204])
        ->and(Json::get($rest, 'list.1.total'))->toBe(1)
        ->and(Json::get($rest, 'state created.password'))->toBeTrue()
        ->and(Json::get($rest, 'state created.language'))->toBe('fr')
        ->and(Json::get($rest, 'state updated.language'))->toBe('de')
        ->and(Json::get($rest, 'state updated.row.email'))->toBe('account-renamed@example.test')
        ->and(Json::get($rest, 'state updated.rest.1.roles'))->toBe([['id' => Fixtures::get()->roleId('reviewer'), 'display_name' => 'HTTP Reviewer']])
        ->and(Json::get($rest, 'state deleted.rest.0'))->toBe(404)
        ->and($rest['owner of the page'])->toBe($migrate ? Accounts::idOf('admin@admin.com') : null)
        ->and($mcp)->toBe($rest);
})->with([[false], [true]]);

/** @return array{string, array<string, mixed>} */
function accountRefusal(string $case): array
{
    $fixtures = Fixtures::get();
    $admin = Accounts::idOf('admin@admin.com');
    $cases = [
        'duplicate email' => ['create', accountNew($fixtures->email('usersapi'))],
        'invalid data' => ['create', ['name' => 'Invalid', 'email' => 'not-an-email', 'password' => 'short']],
        'duplicate email on update' => ['update', ['id' => $fixtures->userId('usersapi'), 'email' => $fixtures->email('userdenied')]],
        'last administrator deletion' => ['delete', ['id' => $admin]],
        'last administrator role removal' => ['update', ['id' => $admin, 'roles' => []]],
        'guest deletion' => ['delete', ['id' => Accounts::idOf('guest@example.com')]],
        'unknown account read' => ['read', ['id' => 999999]],
        'unknown account update' => ['update', ['id' => 999999, 'name' => 'Unknown']],
        'unknown account delete' => ['delete', ['id' => 999999]],
    ];

    return $cases[$case] ?? throw new LogicException('Unknown case ' . $case);
}

it('refuses as REST does and changes nothing', function (string $case, int $status): void {
    [$action, $arguments] = accountRefusal($case);
    $before = Accounts::snapshot();
    $rest = Accounts::rest('usermanager', $action, $arguments);
    expect($rest[0])->toBe($status)
        ->and(Accounts::snapshot())->toBe($before);

    $mcp = Accounts::mcp(Accounts::token('usermanager'), $action, $arguments);
    expect($mcp)->toBe($rest)
        ->and(Accounts::snapshot())->toBe($before);
})->with([
    ['duplicate email', 422],
    ['invalid data', 422],
    ['duplicate email on update', 422],
    ['last administrator deletion', 500],
    ['last administrator role removal', 500],
    ['guest deletion', 500],
    ['unknown account read', 404],
    ['unknown account update', 404],
    ['unknown account delete', 404],
]);

/**
 * The arguments of one account tool, for a call that BookStack must refuse
 * or that the token must not reach.
 *
 * @return array<string, mixed>
 */
function accountArguments(string $action, string $email): array
{
    $target = Fixtures::get()->userId('usersapi');

    return match ($action) {
        'create' => accountNew($email),
        'update' => ['id' => $target, 'name' => 'Refused update', 'roles' => []],
        'read', 'delete' => ['id' => $target],
        default => [],
    };
}

it('refuses each tool without users-manage as REST does and gives no account data', function (string $action): void {
    $arguments = accountArguments($action, 'denied-create@example.test');
    $before = Accounts::snapshot();
    $rest = Accounts::rest('userdenied', $action, $arguments);
    $mcp = Accounts::mcp(Accounts::token('userdenied'), $action, $arguments);

    expect($rest[0])->toBe(403)
        ->and($mcp)->toBe($rest)
        ->and(json_encode($mcp, JSON_THROW_ON_ERROR))->not->toContain('example.test')
        ->and(Accounts::snapshot())->toBe($before);
})->with(['list', 'create', 'read', 'update', 'delete']);

it('refuses the next call as REST does after BookStack removes users-manage from the role', function (): void {
    $fixtures = Fixtures::get();
    $token = Accounts::token('userlosing');
    expect(Accounts::mcp($token, 'list', [])[0])->toBe(200);
    $path = 'roles/' . $fixtures->roleId('userlosing');
    $permissions = Json::array($fixtures->nativeApi('GET', $path)->json(), 'permissions');

    try {
        $remaining = array_values(array_filter($permissions, static fn (mixed $permission): bool => $permission !== 'users-manage'));
        expect($fixtures->nativeApi('PUT', $path, ['permissions' => $remaining])->status)->toBe(200);
        $before = Accounts::snapshot();
        $rest = Accounts::rest('userlosing', 'list', []);

        expect($rest[0])->toBe(403)
            ->and(Accounts::mcp($token, 'list', []))->toBe($rest)
            ->and(Accounts::mcp($token, 'read', ['id' => $fixtures->userId('usersapi')]))->toBe(Accounts::rest('userlosing', 'read', ['id' => $fixtures->userId('usersapi')]))
            ->and(Accounts::snapshot())->toBe($before);
    } finally {
        expect($fixtures->nativeApi('PUT', $path, ['permissions' => $permissions])->status)->toBe(200);
    }
});

it('refuses the next call as REST does when the account removes its own role with users-manage', function (): void {
    $fixtures = Fixtures::get();
    $self = $fixtures->userId('userself');
    $token = Accounts::token('userself');
    expect(Accounts::mcp($token, 'list', [])[0])->toBe(200);

    try {
        $update = Accounts::mcp($token, 'update', ['id' => $self, 'roles' => [$fixtures->roleId('usersapi')]]);
        expect($update[0])->toBe(200)
            ->and(Json::get($update[1], 'roles'))->toBe([['id' => $fixtures->roleId('usersapi'), 'display_name' => 'HTTP User API']]);

        $rest = Accounts::rest('userself', 'list', []);
        expect($rest[0])->toBe(403)
            ->and(Accounts::mcp($token, 'list', []))->toBe($rest)
            ->and(Accounts::mcp($token, 'read', ['id' => $self]))->toBe(Accounts::rest('userself', 'read', ['id' => $self]));
    } finally {
        $fixtures->nativeApi('PUT', 'users/' . $self, ['roles' => [$fixtures->roleId('userself'), $fixtures->roleId('usersapi')]]);
    }
});

/** @return list<string> */
function accountLogLines(int $laravel, int $server): array
{
    $fixtures = Fixtures::get();

    return [
        ...LogLines::after($fixtures->instancePath() . '/storage/logs/laravel.log', $laravel),
        ...LogLines::after($fixtures->runPath() . '/bookstack.log', $server),
    ];
}

function accountLogSize(string $path): int
{
    clearstatcache(true, $path);

    return is_file($path) ? (int) filesize($path) : 0;
}

/**
 * @param list<HttpResponse> $responses
 * @param list<string> $lines
 */
function expectAccountPasswordsHidden(array $responses, int $id, string $first, string $second, array $lines): void
{
    $answers = array_map(Accounts::answer(...), $responses);
    expect(array_column($answers, 0))->toBe([200, 422, 200, 422, 200, 200])
        ->and(Accounts::state($id, $second)['password'])->toBeTrue();
    $log = accountAudit(Accounts::token('auditor'), ['count' => 100, 'sort' => '-id']);
    $everything = json_encode([$responses, $answers, $log, $lines], JSON_THROW_ON_ERROR);
    expect(str_contains($everything, $first))->toBeFalse()
        ->and(str_contains($everything, $second))->toBeFalse();
}

it('keeps the password out of results, errors, the audit log and the logs', function (): void {
    $fixtures = Fixtures::get();
    $laravel = accountLogSize($fixtures->instancePath() . '/storage/logs/laravel.log');
    $server = accountLogSize($fixtures->runPath() . '/bookstack.log');
    $first = 'Secret-' . bin2hex(random_bytes(8));
    $second = 'Secret-' . bin2hex(random_bytes(8));
    $token = Accounts::token('usermanager');
    $email = 'password-probe@example.test';
    $call = static fn (string $action, array $args): HttpResponse => Accounts::response($token, $action, $args);
    $created = $call('create', ['password' => $first] + accountNew($email, 'Password Probe'));
    $id = Json::int($created->json(), 'result.structuredContent.id');

    try {
        $responses = [
            $created,
            $call('create', ['password' => $first] + accountNew($email, 'Password Probe Again')),
            $call('update', ['id' => $id, 'password' => $second]),
            $call('update', ['id' => $id, 'password' => $second, 'email' => $fixtures->email('usersapi')]),
            $call('read', ['id' => $id]),
            $call('list', ['filter' => ['email' => $email]]),
        ];
        expectAccountPasswordsHidden($responses, $id, $first, $second, accountLogLines($laravel, $server));
    } finally {
        $fixtures->nativeApi('DELETE', 'users/' . $id);
    }
});

/**
 * @param array<string, mixed> $query
 *
 * @return array<array-key, mixed>
 */
function accountAudit(string $token, array $query): array
{
    $result = Mcp::result(Mcp::callTool($token, 'bookstack_audit_log_list', $query));
    expect(Json::get($result, 'isError'))->toBeFalse();

    return $result;
}

it('attributes each account action to the account of the token', function (string $via): void {
    $fixtures = Fixtures::get();
    $name = 'Attribution ' . $via;
    $actor = $fixtures->userId('usermanager');
    $call = Accounts::caller($via, 'usermanager');
    $created = $call('create', accountNew('attribution-' . $via . '@example.test', $name));
    $id = Json::int($created[1], 'id');
    expect($call('update', ['id' => $id, 'name' => $name . ' renamed'])[0])->toBe(200)
        ->and($call('delete', ['id' => $id])[0])->toBe(204);

    $auditor = Accounts::token('auditor');
    foreach (['user_create' => $name, 'user_update' => $name . ' renamed', 'user_delete' => $name . ' renamed'] as $type => $detail) {
        $entries = accountAudit($auditor, ['filter' => ['type' => $type, 'detail' => '(' . $id . ') ' . $detail]]);
        expect(array_column(Json::array($entries, 'structuredContent.data'), 'user_id'))->toBe([$actor]);
    }
})->with(['rest', 'mcp']);

it('refuses a token without mcp:admin before BookStack on each account tool', function (string $scope, string $action): void {
    $arguments = accountArguments($action, 'scope-create@example.test');
    $token = OAuth::issue('usermanager', $scope)->accessToken;
    $before = Accounts::snapshot();
    $response = Mcp::callTool($token, 'bookstack_users_' . $action, $arguments);

    expect($response->status)->toBe(403)
        ->and($response->json())->toBe(['error' => 'insufficient_scope'])
        ->and($response->header('WWW-Authenticate'))->toContain('error="insufficient_scope"', 'mcp:admin')
        ->and(Accounts::snapshot())->toBe($before);
})->with([OAuth::READ, OAuth::WRITE])->with(['list', 'create', 'read', 'update', 'delete']);

/**
 * The field names that the description of the list tool gives for one use:
 * "Filter by ..." or "Sort by ...". A sentence "Filter or sort by ..." gives
 * the same names to both uses.
 *
 * @return list<string>
 */
function accountListFields(string $use): array
{
    $description = Catalog::find('bookstack_users_list')->description ?? '';
    $found = preg_match('/(?:' . $use . '|Filter or sort) by ([^.]+)\./', $description, $match);
    $names = $found === 1 ? preg_split('/,\s*(?:or\s+)?|\s+or\s+/', $match[1]) : false;

    return is_array($names) ? $names : [];
}

it('applies each field that the list description announces for a filter, as REST does', function (): void {
    $fields = accountListFields('Filter');
    $token = Accounts::token('usermanager');
    $answers = [];

    foreach ($fields as $field) {
        $value = match (true) {
            $field === 'id' => '0',
            str_ends_with($field, '_at') => '2020-01-01',
            default => 'a',
        };
        $arguments = ['filter' => [$field . ':gt' => $value]];
        $answers[$field] = [Accounts::rest('usermanager', 'list', $arguments)[0], Accounts::mcp($token, 'list', $arguments)[0]];
    }

    expect($fields)->toContain('email')
        ->and($answers)->toBe(array_fill_keys($fields, [200, 200]));
});

it('sorts by each field that the list description announces for a sort, as REST does', function (): void {
    $fields = accountListFields('Sort');
    $token = Accounts::token('usermanager');
    $answers = [];

    foreach ($fields as $field) {
        $arguments = ['sort' => $field];
        $answers[$field] = [Accounts::rest('usermanager', 'list', $arguments)[0], Accounts::mcp($token, 'list', $arguments)[0]];
    }

    expect($fields)->toContain('last_activity_at', 'created_at')
        ->and($answers)->toBe(array_fill_keys($fields, [200, 200]));
});

/**
 * The number of audit log entries of each type that name the account.
 *
 * @return array<string, int>
 */
function accountLogEntries(int $id, string $name): array
{
    $count = static fn (string $type): int => count(Json::array(AuditLog::read(['filter' => ['type' => $type, 'detail' => '(' . $id . ') ' . $name]]), 'data'));

    return ['user_create' => $count('user_create'), 'user_update' => $count('user_update')];
}

/**
 * An update with a role that does not exist, on a dedicated account that has
 * one role: the answer, the role links and the number of audit log entries
 * of the account after the call.
 *
 * @return array<string, mixed>
 */
function accountRoleError(string $via): array
{
    $fixtures = Fixtures::get();
    $made = $fixtures->nativeApi('POST', 'users', [
        'name' => 'Role Error ' . $via,
        'email' => 'role-error-' . $via . '@example.test',
        'password' => 'Role-error-pass-1',
        'roles' => [$fixtures->roleId('reader')],
    ]);
    $id = Json::int($made->json(), 'id');

    try {
        $answer = Accounts::caller($via, 'usermanager')('update', ['id' => $id, 'roles' => [999999]]);

        return [
            'status' => $answer[0],
            'body' => $answer[1],
            'roles' => Accounts::state($id, null)['roles'],
            'log' => accountLogEntries($id, 'Role Error ' . $via),
        ];
    } finally {
        $fixtures->nativeApi('DELETE', 'users/' . $id);
    }
}

it('answers an update with a role that does not exist as REST does, with the same roles left and no log entry', function (): void {
    $rest = accountRoleError('rest');
    $mcp = accountRoleError('mcp');

    expect($rest['status'])->toBe(500)
        ->and($rest['roles'])->toBe([])
        ->and($rest['log'])->toBe(['user_create' => 1, 'user_update' => 0])
        ->and($mcp)->toBe($rest);
});

it('refuses a creation with a role that does not exist as REST does and creates no account', function (): void {
    $arguments = accountNew('role-error-create@example.test', 'Role Error Create');
    $arguments['roles'] = [999999];
    $before = Accounts::snapshot();
    $rest = Accounts::rest('usermanager', 'create', $arguments);
    expect($rest[0])->toBe(500)
        ->and(Accounts::snapshot())->toBe($before);

    $mcp = Accounts::mcp(Accounts::token('usermanager'), 'create', $arguments);
    expect($mcp)->toBe($rest)
        ->and(Accounts::snapshot())->toBe($before);
});

/**
 * A deletion that names a recipient of the content that does not exist, on a
 * dedicated account that owns a dedicated page.
 *
 * @return array<string, mixed>
 */
function accountDeletedForMissingRecipient(string $via): array
{
    $fixtures = Fixtures::get();
    $call = Accounts::caller($via, 'usermanager');
    $page = accountPage();
    $id = 0;

    try {
        $id = Json::int($call('create', accountNew('missing-recipient-' . $via . '@example.test', 'Missing Recipient ' . $via))[1], 'id');
        expect($fixtures->nativeApi('PUT', 'content-permissions/page/' . $page, ['owner_id' => $id])->status)->toBe(200);
        $deleted = $call('delete', ['id' => $id, 'migrate_ownership_id' => 999999]);
        $row = Database::rows('entities', ['id' => $page, 'type' => 'page'])[0] ?? [];

        return [
            'status' => $deleted[0],
            'account' => $fixtures->nativeApi('GET', 'users/' . $id)->status,
            'owned_by' => array_key_exists('owned_by', $row) ? $row['owned_by'] : '<no row>',
            'owner' => Json::get($fixtures->nativeApi('GET', 'content-permissions/page/' . $page)->json(), 'owner'),
        ];
    } finally {
        accountCleanUp($page, $id);
    }
}

it('deletes the account and leaves the page without an owner when the recipient does not exist, as REST does', function (): void {
    $rest = accountDeletedForMissingRecipient('rest');
    $mcp = accountDeletedForMissingRecipient('mcp');

    expect($rest)->toBe(['status' => 204, 'account' => 404, 'owned_by' => null, 'owner' => null])
        ->and($mcp)->toBe($rest);
});
