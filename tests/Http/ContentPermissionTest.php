<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

function permissionBook(): int
{
    $book = Fixtures::get()->nativeApi('POST', 'books', ['name' => 'Permissions ' . bin2hex(random_bytes(6))]);

    return Json::int($book->json(), 'id');
}

/** @return array{view: bool, create: bool, update: bool, delete: bool} */
function permissionFlags(bool $view): array
{
    return ['view' => $view, 'create' => false, 'update' => false, 'delete' => false];
}

/** @return array<array-key, mixed> */
function readBookPermissions(int $id): array
{
    $read = Fixtures::get()->nativeApi('GET', 'content-permissions/book/' . $id);
    expect($read->status)->toBe(200);

    return $read->json();
}

it('reads the same owner and permission overrides as REST with read consent', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::issue('restrictions', OAuth::READ)->accessToken;
    $shelf = $fixtures->nativeApi('POST', 'shelves', ['name' => 'Permissions ' . bin2hex(random_bytes(6))]);
    $items = [
        'book' => $fixtures->bookId(), 'chapter' => $fixtures->chapterId(),
        'page' => $fixtures->pageId('shared'), 'bookshelf' => Json::int($shelf->json(), 'id'),
    ];
    foreach ($items as $type => $id) {
        $rest = $fixtures->nativeReadAs('restrictions', "content-permissions/{$type}/{$id}");
        expect($rest->status)->toBe(200);
        $result = Mcp::result(Mcp::callTool($token, 'bookstack_content_permissions_read', ['contentType' => $type, 'contentId' => $id]));
        expect(Json::get($result, 'isError'))->toBeFalse()
            ->and(Json::get($result, 'structuredContent'))->toBe($rest->json());
    }
});

it('changes the owner, role and fallback permissions and clears overrides as REST does', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::issue('restrictions', OAuth::WRITE)->accessToken;
    $id = permissionBook();
    $twin = permissionBook();
    $changes = [
        'owner_id' => $fixtures->userId('writer'),
        'role_permissions' => [['role_id' => $fixtures->roleId('reader')] + permissionFlags(false)],
        'fallback_permissions' => ['inheriting' => false] + permissionFlags(true),
    ];
    foreach ([$changes, ['role_permissions' => []], ['fallback_permissions' => null]] as $body) {
        $rest = $fixtures->nativeAs('restrictions', 'PUT', 'content-permissions/book/' . $twin, $body);
        expect($rest->status)->toBe(200);
        $args = ['contentType' => 'book', 'contentId' => $id] + $body;
        $result = Mcp::result(Mcp::callTool($token, 'bookstack_content_permissions_update', $args));
        expect(Json::get($result, 'isError'))->toBeFalse()
            ->and(Json::get($result, 'structuredContent'))->toBe($rest->json())
            ->and(readBookPermissions($id))->toBe(readBookPermissions($twin))
            ->and(readBookPermissions($id))->toBe($rest->json());
    }
});

function checkReaderAccess(string $token, int $book, int $page, int $status): void
{
    foreach (['books' => $book, 'pages' => $page] as $family => $id) {
        $rest = Fixtures::get()->nativeReadAs('reader', $family . '/' . $id);
        expect($rest->status)->toBe($status);
        $result = Mcp::result(Mcp::callTool($token, "bookstack_{$family}_read", ['id' => $id]));
        expect(Json::get($result, 'isError'))->toBe($status !== 200);
        if ($status === 200) {
            expect(Json::int($result, 'structuredContent.id'))->toBe($id);
        } else {
            expect(Json::string($result, 'content.0.text'))->toContain("BookStack returned HTTP {$status}:");
        }
    }
}

it('removes and restores reader access to the book and its page on both interfaces', function (): void {
    $fixtures = Fixtures::get();
    $book = permissionBook();
    $page = Json::int($fixtures->nativeApi('POST', 'pages', [
        'name' => 'Inherited access', 'book_id' => $book, 'html' => '<p>Read me.</p>',
    ])->json(), 'id');
    $manager = OAuth::issue('restrictions', OAuth::WRITE)->accessToken;
    $reader = OAuth::issue('reader', OAuth::READ)->accessToken;
    checkReaderAccess($reader, $book, $page, 200);
    foreach ([false, true] as $view) {
        $result = Mcp::result(Mcp::callTool($manager, 'bookstack_content_permissions_update', [
            'contentType' => 'book', 'contentId' => $book,
            'role_permissions' => [['role_id' => $fixtures->roleId('reader')] + permissionFlags($view)],
        ]));
        expect(Json::get($result, 'isError'))->toBeFalse();
        checkReaderAccess($reader, $book, $page, $view ? 200 : 404);
    }
});

it('preserves permissions on a native refusal', function (string $account, string $type, int $status, string $action): void {
    $fixtures = Fixtures::get();
    $id = $status === 404 ? $fixtures->hiddenParentId('book') : $fixtures->bookId();
    $before = readBookPermissions($id);
    $token = OAuth::issue($account, OAuth::WRITE)->accessToken;
    $body = $action === 'read' ? [] : ['owner_id' => $fixtures->userId('reader')];
    $method = $action === 'read' ? 'GET' : 'PUT';
    $rest = $fixtures->nativeAs($account, $method, "content-permissions/{$type}/{$id}", $body);
    expect($rest->status)->toBe($status);
    $args = ['contentType' => $type, 'contentId' => $id] + $body;
    $result = Mcp::result(Mcp::callTool($token, 'bookstack_content_permissions_' . $action, $args));
    expect(Json::get($result, 'isError'))->toBeTrue()
        ->and(Json::string($result, 'content.0.text'))->toBe("BookStack returned HTTP {$status}: " . Json::string($rest->json(), 'error.message'))
        ->and(readBookPermissions($id))->toBe($before);
})->with([['reader', 'book', 403], ['restrictions', 'book', 404]])->with(['read', 'update']);

it('leaves invalid permission changes to BookStack validation', function (string $field, array $invalid): void {
    $fixtures = Fixtures::get();
    $id = permissionBook();
    $before = readBookPermissions($id);
    $body = ['owner_id' => $fixtures->userId('writer'), $field => $invalid];
    $rest = $fixtures->nativeAs('restrictions', 'PUT', 'content-permissions/book/' . $id, $body);
    expect($rest->status)->toBe(422);
    $token = OAuth::issue('restrictions', OAuth::WRITE)->accessToken;
    $args = ['contentType' => 'book', 'contentId' => $id] + $body;
    $result = Mcp::result(Mcp::callTool($token, 'bookstack_content_permissions_update', $args));
    expect(Json::get($result, 'isError'))->toBeTrue()
        ->and(Json::string($result, 'content.0.text'))->toBe('BookStack returned HTTP 422: ' . Json::string($rest->json(), 'error.message') . $rest->validationDetails())
        ->and(readBookPermissions($id))->toBe($before);
})->with([
    'unknown role' => ['role_permissions', [['role_id' => 99999999] + permissionFlags(true)]],
    'missing fallback flags' => ['fallback_permissions', ['inheriting' => false]],
]);

it('requires write consent before changing permissions', function (): void {
    $id = permissionBook();
    $before = readBookPermissions($id);
    $token = OAuth::issue('restrictions', OAuth::READ)->accessToken;
    $response = Mcp::callTool($token, 'bookstack_content_permissions_update', [
        'contentType' => 'book', 'contentId' => $id, 'owner_id' => Fixtures::get()->userId('writer'),
    ]);
    expect($response->status)->toBe(403)
        ->and($response->header('WWW-Authenticate'))->toContain('error="insufficient_scope"', 'scope="mcp:read mcp:write"')
        ->and(readBookPermissions($id))->toBe($before);
});

it('refuses a content type outside the enum of the tool before calling BookStack', function (string $type, string $action): void {
    $id = permissionBook();
    $before = readBookPermissions($id);
    $token = OAuth::issue('restrictions', OAuth::WRITE)->accessToken;
    $body = $action === 'read' ? [] : ['owner_id' => Fixtures::get()->userId('writer')];
    $result = Mcp::result(Mcp::callTool($token, 'bookstack_content_permissions_' . $action, ['contentType' => $type, 'contentId' => $id] + $body));
    expect(Json::get($result, 'isError'))->toBeTrue()
        ->and(Json::string($result, 'content.0.text'))->toBe('The "contentType" argument must be one of: page, chapter, book, bookshelf.')
        ->and(readBookPermissions($id))->toBe($before);
})->with(['a path' => 'book/12', 'an unknown type' => 'unknown'])->with(['read', 'update']);
