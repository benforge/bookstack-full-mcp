<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\DisabledFamilies;
use BookStackFullMcp\Tests\Http\Support\DisposableAccount;
use BookStackFullMcp\Tests\Http\Support\EmailAddresses;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/*
 * The permission form of BookStack offers every role except Admin, and finds
 * an owner with its user search for select lists (UserSearchController::forSelect).
 * The tool gives the same roles and accounts, with the same access rule.
 */

const CHOICES_TOOL = 'bookstack_content_permissions_choices_list';

/**
 * The roles of the permission form, from the REST API as the admin.
 *
 * @return list<array{id: int, name: string}>
 */
function choicesExpectedRoles(): array
{
    $roles = [];
    foreach (Json::array(Fixtures::get()->nativeApi('GET', 'roles?count=500&sort=display_name')->json(), 'data') as $role) {
        if (is_array($role) && $role['system_name'] !== 'admin') {
            $roles[] = ['id' => Json::int($role, 'id'), 'name' => Json::string($role, 'display_name')];
        }
    }

    return $roles;
}

/**
 * The first 20 accounts by name, from the REST API as the admin.
 *
 * @return list<array{id: int, name: string}>
 */
function choicesExpectedUsers(string $search): array
{
    $filter = $search === '' ? '' : '&' . http_build_query(['filter' => ['name:like' => '%' . $search . '%']]);
    $listing = Fixtures::get()->nativeApi('GET', 'users?count=20&sort=name' . $filter)->json();

    $users = [];
    foreach (Json::array($listing, 'data') as $user) {
        $users[] = ['id' => Json::int((array) $user, 'id'), 'name' => Json::string((array) $user, 'name')];
    }

    return $users;
}

/** @param array<string, mixed> $arguments */
function choicesCall(string $token, array $arguments = []): HttpResponse
{
    return Mcp::callTool($token, CHOICES_TOOL, $arguments);
}

it('asks a token without write consent for the write scope, as for the other write tools', function (): void {
    $token = OAuth::issue('restrictions', OAuth::READ)->accessToken;
    $choices = choicesCall($token);
    $update = Mcp::callTool($token, 'bookstack_content_permissions_update', ['contentType' => 'book', 'contentId' => Fixtures::get()->bookId()]);

    expect($choices->status)->toBe(403)
        ->and($choices->header('WWW-Authenticate'))->toContain('error="insufficient_scope"', 'scope="mcp:read mcp:write"')
        ->and($choices->header('WWW-Authenticate'))->toBe($update->header('WWW-Authenticate'))
        ->and($choices->json())->toBe($update->json())
        ->and($choices->body)->not->toContain('HTTP Reader');
});

it('lists the roles except Admin and the first 20 accounts by name, with one right to choose them', function (string $right): void {
    DisposableAccount::with(['access-api', $right], function (DisposableAccount $account): void {
        $response = choicesCall($account->token(OAuth::WRITE));
        $result = Mcp::result($response);
        $total = Json::int(Fixtures::get()->nativeApi('GET', 'users?count=1')->json(), 'total');

        expect(Json::get($result, 'isError'))->toBeFalse()
            ->and(Json::get($result, 'structuredContent'))->toBe(['roles' => choicesExpectedRoles(), 'users' => choicesExpectedUsers('')])
            ->and(array_column(choicesExpectedRoles(), 'name'))->toContain('Editor', 'HTTP Reader', $account->name)
            ->and(array_column(choicesExpectedRoles(), 'name'))->not->toContain('Admin')
            ->and($total)->toBeGreaterThan(20)
            ->and(EmailAddresses::in($response->body))->toBe([])
            ->and(EmailAddresses::in(Fixtures::get()->nativeApi('GET', 'users?count=20&sort=name')->body))->not->toBe([]);
    });
})->with(['restrictions-manage-all', 'restrictions-manage-own', 'users-manage']);

it('lists only the accounts whose name contains the search text, as the user search of BookStack', function (string $search, string $like): void {
    $token = OAuth::issue('restrictions', OAuth::WRITE)->accessToken;
    $result = Mcp::result(choicesCall($token, ['search' => $search]));
    $users = Json::array($result, 'structuredContent.users');

    expect(Json::get($result, 'isError'))->toBeFalse()
        ->and($users)->toBe(choicesExpectedUsers($like))
        ->and(Json::array($result, 'structuredContent.roles'))->toBe(choicesExpectedRoles());

    if ($like !== '') {
        expect($users)->not->toBe([])
            ->and($users)->not->toBe(choicesExpectedUsers(''));
    }
})->with([
    'a part of a name' => ['rEstri', 'rEstri'],
    'spaces around the text' => ['  writer ', 'writer'],
    'no text' => ['', ''],
    // BookStack reads the text "0" as empty.
    'the text 0' => ['0', ''],
]);

it('refuses an account without a right to choose the roles and accounts, as BookStack refuses it', function (): void {
    $token = OAuth::issue('reader', OAuth::WRITE)->accessToken;
    $rest = Fixtures::get()->nativeReadAs('reader', 'recycle-bin');
    $response = choicesCall($token);
    $result = Mcp::result($response);

    expect($rest->status)->toBe(403)
        ->and(Json::get($result, 'isError'))->toBeTrue()
        ->and(Json::string($result, 'content.0.text'))->toBe('BookStack returned HTTP 403: ' . Json::string($rest->json(), 'error.message'))
        ->and($result)->not->toHaveKey('structuredContent')
        ->and($response->body)->not->toContain('HTTP Reader');
});

/**
 * Runs the check while the guest account can use the API, manage accounts
 * and manage all permissions, as a public instance allows. Then puts back the
 * permissions of the guest role and the public setting.
 *
 * @param Closure(int): void $check gets the ID of the guest account
 */
function choicesAsPublicGuest(Closure $check): void
{
    $fixtures = Fixtures::get();
    $role = 'roles/' . Json::int(Database::rows('roles', ['system_name' => 'public'])[0] ?? [], 'id');
    $permissions = Json::array($fixtures->nativeApi('GET', $role)->json(), 'permissions');
    $public = Database::rows('settings', ['setting_key' => 'app-public'])[0]['value'] ?? null;
    expect($fixtures->nativeApi('PUT', $role, ['permissions' => ['access-api', 'restrictions-manage-all', 'users-manage']])->status)->toBe(200);
    Database::setting('app-public', 'true');

    try {
        $check(Json::int(Database::rows('users', ['system_name' => 'public'])[0] ?? [], 'id'));
    } finally {
        Database::setting('app-public', is_string($public) ? $public : null);
        $fixtures->nativeApi('PUT', $role, ['permissions' => $permissions]);
    }
}

it('refuses the guest account as BookStack refuses it, also with every right to choose', function (): void {
    $rest = Fixtures::get()->nativeReadAs('reader', 'recycle-bin');

    choicesAsPublicGuest(function (int $guest) use ($rest): void {
        $token = DisposableAccount::tokenFor($guest, OAuth::WRITE);
        $own = Mcp::result(Mcp::callTool($token, 'bookstack_my_account_read', []));
        $result = Mcp::result(choicesCall($token));

        expect(Json::get($own, 'structuredContent.id'))->toBe($guest)
            ->and(Json::get($result, 'isError'))->toBeTrue()
            ->and(Json::string($result, 'content.0.text'))->toBe('BookStack returned HTTP 403: ' . Json::string($rest->json(), 'error.message'))
            ->and($result)->not->toHaveKey('structuredContent');
    });
});

it('lists and calls the tool only while its families are on', function (string $family): void {
    $token = OAuth::issue('restrictions', OAuth::WRITE)->accessToken;
    $names = [];
    $call = null;

    DisabledFamilies::with([$family], function () use ($token, &$names, &$call): void {
        $names = array_column(Json::array(Mcp::result(Mcp::legacy($token, 'tools/list')), 'tools'), 'name');
        $call = choicesCall($token);
    });

    expect($names)->not->toContain(CHOICES_TOOL)
        ->and($names)->toContain('bookstack_pages_list')
        ->and($call?->status)->toBe(400)
        ->and(Json::get($call?->json() ?? [], 'error.message'))->toBe('Tool [' . CHOICES_TOOL . '] is disabled on this BookStack instance.')
        ->and($call?->body)->not->toContain('HTTP Reader');
    expect(Json::get(Mcp::result(choicesCall($token)), 'isError'))->toBeFalse();
})->with(['content-permissions', 'write']);

it('gives an owner and a role permission to a book with read and write consent only', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::issue('restrictions', OAuth::WRITE)->accessToken;
    $book = Json::int($fixtures->nativeApi('POST', 'books', ['name' => 'Choices ' . bin2hex(random_bytes(6))])->json(), 'id');
    $choices = Mcp::result(choicesCall($token, ['search' => 'HTTP Writer']));
    $owner = Json::int($choices, 'structuredContent.users.0.id');
    $roles = array_column(Json::array($choices, 'structuredContent.roles'), 'id', 'name');
    $role = $roles['HTTP Reader'] ?? null;
    expect(Json::array($choices, 'structuredContent.users'))->toBe([['id' => $fixtures->userId('writer'), 'name' => 'HTTP Writer']])
        ->and($role)->toBe($fixtures->roleId('reader'));

    $flags = ['view' => true, 'create' => false, 'update' => false, 'delete' => false];
    $update = Mcp::result(Mcp::callTool($token, 'bookstack_content_permissions_update', [
        'contentType' => 'book', 'contentId' => $book, 'owner_id' => $owner, 'role_permissions' => [['role_id' => $role] + $flags],
    ]));
    $saved = $fixtures->nativeApi('GET', 'content-permissions/book/' . $book)->json();

    expect(Json::get($update, 'isError'))->toBeFalse()
        ->and(Json::int($saved, 'owner.id'))->toBe($fixtures->userId('writer'))
        ->and(Json::array($saved, 'role_permissions'))->toHaveCount(1)
        ->and(Json::int($saved, 'role_permissions.0.role_id'))->toBe($fixtures->roleId('reader'))
        ->and(Json::get($saved, 'role_permissions.0.view'))->toBeTrue()
        ->and(Json::get($saved, 'role_permissions.0.update'))->toBeFalse();
});

it('gives an account name and a role name in the form of an email address as BookStack records them, in the name fields only', function (): void {
    $name = 'http-named-' . bin2hex(random_bytes(4)) . '@example.test';

    DisposableAccount::with(['access-api', 'restrictions-manage-all'], function (DisposableAccount $account) use ($name): void {
        $rest = Fixtures::get()->nativeApi('GET', 'users/' . $account->id)->json();
        $response = choicesCall($account->token(OAuth::WRITE), ['search' => $name]);
        $result = Mcp::result($response);
        $role = array_search(['id' => $account->roleId, 'name' => $name], Json::array($result, 'structuredContent.roles'), true);

        expect(Json::string($rest, 'email'))->not->toBe($name)
            ->and(Json::array($result, 'structuredContent.users'))->toBe([['id' => $account->id, 'name' => $name]])
            ->and($role)->toBeInt()
            ->and(json_decode(Json::string($result, 'content.0.text'), true))->toBe(Json::get($result, 'structuredContent'))
            ->and(EmailAddresses::fields($result, $name))->toBe(['content.0.text', 'structuredContent.roles.' . $role . '.name', 'structuredContent.users.0.name'])
            ->and(substr_count($response->body, $name))->toBe(4)
            ->and(EmailAddresses::in($response->body))->toBe([$name]);
    }, $name);
});
