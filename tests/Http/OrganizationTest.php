<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/**
 * @param array<string, mixed> $arguments
 * @return array<array-key, mixed>
 */
function organizationCall(string $token, string $resource, string $action, array $arguments): array
{
    $tool = 'bookstack_' . $resource . '_' . $action;
    $response = Mcp::callTool($token, $tool, $arguments);
    expect($response->status)->toBe(200)
        ->and(Json::get($response->json(), 'error'))->toBeNull($tool);

    return Json::array($response->json(), 'result');
}

/**
 * @param array<array-key, mixed> $result
 * @return array<array-key, mixed>
 */
function organizationContent(array $result): array
{
    expect(Json::get($result, 'isError'))->toBeFalse(Json::encode($result));

    return Json::array($result, 'structuredContent');
}

/**
 * @param array<string, mixed> $fields
 * @return array{int, int}
 */
function organizationCreateTwins(string $token, string $resource, array $fields): array
{
    $suffix = bin2hex(random_bytes(5));
    $mcpName = 'MCP ' . $suffix;
    $restName = 'REST ' . $suffix;
    $mcp = organizationContent(organizationCall($token, $resource, 'create', ['name' => $mcpName] + $fields));
    $rest = Fixtures::get()->nativeAs('writer', 'POST', $resource, ['name' => $restName] + $fields);
    expect($rest->status)->toBe(200)
        ->and(array_keys($mcp))->toBe(array_keys($rest->json()))
        ->and(Json::get($mcp, 'name'))->toBe($mcpName)
        ->and(Json::get($rest->json(), 'name'))->toBe($restName)
        ->and(organizationTags($mcp))->toBe(organizationTags($rest->json()));

    return [Json::int($mcp, 'id'), Json::int($rest->json(), 'id')];
}

/**
 * @param array<array-key, mixed> $entity
 * @return list<array{string, string}>
 */
function organizationTags(array $entity): array
{
    return array_values(array_map(
        static fn (mixed $tag): array => [Json::string((array) $tag, 'name'), Json::string((array) $tag, 'value')],
        Json::array($entity, 'tags'),
    ));
}

/** @return array<array-key, mixed> */
function organizationRead(string $resource, int $id, string $account = 'writer'): array
{
    $response = Fixtures::get()->nativeReadAs($account, $resource . '/' . $id);
    expect($response->status)->toBe(200);

    return $response->json();
}

/**
 * @param array<array-key, mixed> $mcp */
function organizationError(array $mcp, HttpResponse $rest, int $status): void
{
    expect($rest->status)->toBe($status)
        ->and(Json::get($mcp, 'isError'))->toBeTrue()
        ->and(Json::get($mcp, 'structuredContent'))->toBeNull()
        ->and(Json::string($mcp, 'content.0.text'))
        ->toBe('BookStack returned HTTP ' . $status . ': ' . Json::string($rest->json(), 'error.message'));
}

/**
 * @param array<array-key, mixed> $mcp */
function organizationDeleted(array $mcp, HttpResponse $rest): void
{
    expect([$rest->status, $rest->body])->toBe([204, ''])
        ->and(Json::get($mcp, 'isError'))->toBeFalse()
        ->and(Json::get($mcp, 'structuredContent'))->toBeNull()
        ->and(Json::get($mcp, 'content.0.text'))->toBe('Done.');
}

/** @return list<int> */
function organizationBookIds(int $shelfId, string $account = 'writer'): array
{
    return array_values(array_map(
        static fn (mixed $book): int => Json::int((array) $book, 'id'),
        Json::array(organizationRead('shelves', $shelfId, $account), 'books'),
    ));
}

/** @return list<array{int, int}> */
function organizationLinks(int $shelfId): array
{
    $rows = Database::rows('bookshelves_books', ['bookshelf_id' => $shelfId]);
    usort($rows, static fn (array $a, array $b): int => [$a['order'], $a['book_id']] <=> [$b['order'], $b['book_id']]);

    return array_map(static fn (array $row): array => [Json::int($row, 'book_id'), Json::int($row, 'order')], $rows);
}

/** @return list<array{string, int}> */
function organizationAudit(string $type, int $id): array
{
    $response = Fixtures::get()->nativeApi('GET', 'audit-log?' . http_build_query([
        'filter' => ['loggable_type' => $type, 'loggable_id' => $id],
        'sort' => 'id',
    ]));
    expect($response->status)->toBe(200);

    return array_values(array_map(
        static fn (mixed $row): array => [Json::string((array) $row, 'type'), Json::int((array) $row, 'user_id')],
        Json::array($response->json(), 'data'),
    ));
}

it('lists and reads existing books and shelves as REST does', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('reader', OAuth::READ)->accessToken;
    $book = $fixtures->secondBookId();
    $hidden = $fixtures->hiddenParentId('book');
    $shelves = [];

    foreach ([[$book, $hidden], [$fixtures->bookId()]] as $books) {
        $shelves[] = Json::int($fixtures->nativeApi('POST', 'shelves', [
            'name' => 'Existing shelf ' . bin2hex(random_bytes(5)), 'books' => $books,
        ])->json(), 'id');
    }

    $hiddenShelf = Json::int($fixtures->nativeApi('POST', 'shelves', ['name' => 'Hidden test shelf'])->json(), 'id');
    $none = ['view' => false, 'create' => false, 'update' => false, 'delete' => false];
    expect($fixtures->nativeApi('PUT', 'content-permissions/bookshelf/' . $hiddenShelf, [
        'fallback_permissions' => ['inheriting' => false] + $none,
    ])->status)->toBe(200);

    expectOrganizationReadParity($fixtures, $token, ['books' => [$book, $hidden], 'shelves' => [$shelves[0], $hiddenShelf]]);

    expect(Json::get(organizationRead('books', $book, 'reader'), 'contents.0.id'))->toBe($fixtures->chapterId())
        ->and(organizationBookIds($shelves[0], 'reader'))->toBe([$book]);
});

it('creates and updates tags as REST does', function (string $resource, string $type): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $writer = $fixtures->userId('writer');
    $initial = [['name' => 'Kind', 'value' => 'Old'], ['name' => 'Flag']];
    $changes = [
        [['tags' => [['name' => 'Kind', 'value' => 'Changed'], ['name' => 'New', 'value' => 'Yes']]], [['Kind', 'Changed'], ['New', 'Yes']]],
        [[], [['Kind', 'Changed'], ['New', 'Yes']]],
        [['tags' => []], []],
    ];

    $fields = match ($resource) {
        'books' => ['description_html' => '<p>Initial <strong>description</strong>.</p>', 'default_template_id' => 0],
        'shelves' => ['description' => 'Initial description.'],
        default => ['book_id' => $fixtures->bookId(), 'html' => '<p>Initial page.</p>'],
    };
    [$mcpId, $restId] = organizationCreateTwins($token, $resource, $fields + ['tags' => $initial]);
    expectInitialOrganizationTags($resource, $mcpId, $restId, $writer);

    expectOrganizationTagUpdates($fixtures, $token, $resource, $mcpId, $restId, $writer, $changes);

    $expectedAudit = [[$type . '_create', $writer], ...array_fill(0, 3, [$type . '_update', $writer])];
    expect(organizationAudit($type, $mcpId))->toBe($expectedAudit)
        ->and(organizationAudit($type, $restId))->toBe($expectedAudit);
})->with([['books', 'book'], ['shelves', 'bookshelf'], ['pages', 'page']]);

it('changes ordered shelf links like REST and keeps books when the shelf is deleted', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $writer = $fixtures->userId('writer');
    $first = $fixtures->bookId();
    $second = $fixtures->secondBookId();
    $hidden = $fixtures->hiddenParentId('book');
    $third = Json::int($fixtures->nativeApi('POST', 'books', ['name' => 'Third shelf book'])->json(), 'id');
    [$mcpId, $restId] = organizationCreateTwins($token, 'shelves', ['books' => [$second, $hidden, $first, 99999999, $second]]);
    expect(organizationBookIds($mcpId))->toBe([$second, $first])
        ->and(organizationLinks($mcpId))->toBe([[$second, 0], [$first, 2]])
        ->and(organizationLinks($mcpId))->toBe(organizationLinks($restId));

    // The writer cannot see or remove the link added by the admin.
    foreach ([$mcpId, $restId] as $id) {
        expect($fixtures->nativeApi('PUT', 'shelves/' . $id, ['books' => [$second, $first, $hidden]])->status)->toBe(200);
    }

    expectShelfLinkUpdates($fixtures, $token, $mcpId, $restId, $first, $second, $third, $hidden);

    expectShelfDeletion($fixtures, $token, $mcpId, $restId, $writer, $first, $hidden);
});

it('deletes books with their chapters and pages and keeps the remaining shelf books as REST does', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $writer = $fixtures->userId('writer');
    $kept = $fixtures->bookId();
    [$mcpId, $restId] = organizationCreateTwins($token, 'books', []);
    $trees = seedOrganizationBookTrees($fixtures, $mcpId, $restId, $kept);

    organizationDeleted(
        organizationCall($token, 'books', 'delete', ['id' => $mcpId]),
        $fixtures->nativeAs('writer', 'DELETE', 'books/' . $restId),
    );

    foreach ($trees as $book => [$chapter, $nested, $direct, $shelf, $links]) {
        foreach (['books' => [$book], 'chapters' => [$chapter], 'pages' => [$nested, $direct]] as $resource => $ids) {
            foreach ($ids as $id) {
                expect($fixtures->nativeReadAs('writer', $resource . '/' . $id)->status)->toBe(404)
                    ->and(Json::get(Database::rows('entities', ['id' => $id]), '0.deleted_at'))->not->toBeNull();
            }
        }

        expect(organizationAudit('book', $book))->toBe([['book_create', $writer], ['book_delete', $writer]])
            ->and(organizationBookIds($shelf))->toBe([$kept])
            ->and(organizationLinks($shelf))->toBe($links)
            ->and(Json::get(Database::rows('deletions', ['deletable_type' => 'book', 'deletable_id' => $book]), '0.deleted_by'))->toBe($writer);
    }
});

it('refuses book and shelf writes without consent or BookStack rights and preserves content and links', function (): void {
    $fixtures = Fixtures::get();
    $writerToken = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $readConsent = OAuth::token('writer', OAuth::READ)->accessToken;
    $readerToken = OAuth::token('reader', OAuth::WRITE)->accessToken;
    $book = $fixtures->bookId();

    expectOrganizationWriteRefusals($fixtures, $book, $writerToken, $readConsent, $readerToken);
});

it('refuses malformed book and shelf arguments before changing existing links', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $id = Json::int($fixtures->nativeApi('POST', 'shelves', ['name' => 'Shelf with stable links', 'books' => [$fixtures->bookId()]])->json(), 'id');
    $links = organizationLinks($id);
    $before = organizationRead('shelves', $id);
    $audit = organizationAudit('bookshelf', $id);

    expectInvalidOrganizationArguments($token, $id);

    foreach ([(object) [], [$fixtures->bookId(), '1'], [[$fixtures->bookId()]]] as $wrong) {
        foreach (['create' => ['name' => 'Invalid new shelf'], 'update' => ['id' => $id, 'name' => 'Invalid update']] as $action => $fields) {
            $mcp = organizationCall($token, 'shelves', $action, $fields + ['books' => $wrong]);
            expect(Json::get($mcp, 'isError'))->toBeTrue()
                ->and(Json::string($mcp, 'content.0.text'))->toContain('"books" argument must be of type array');
        }
    }

    expect(organizationLinks($id))->toBe($links)
        ->and(organizationRead('shelves', $id))->toBe($before)
        ->and(organizationAudit('bookshelf', $id))->toBe($audit);
});

function expectPagedOrganizationList(Fixtures $fixtures, string $resource, string $token, int $hiddenId): void
{
    $pageIds = [];
    foreach ([0, 1] as $offset) {
        $arguments = ['count' => 1, 'offset' => $offset, 'sort' => '-id'];
        $rest = $fixtures->nativeReadAs('reader', $resource . '?' . http_build_query($arguments));
        $mcp = organizationContent(organizationCall($token, $resource, 'list', $arguments));

        expect($rest->status)->toBe(200)
            ->and($mcp)->toBe($rest->json())
            ->and(Json::array($mcp, 'data'))->toHaveCount(1)
            ->and(Json::get($mcp, 'data.0.id'))->not->toBe($hiddenId);
        $pageIds[] = Json::int($mcp, 'data.0.id');
    }

    expect($pageIds[0])->not->toBe($pageIds[1]);
}

/** @param array<string, array{int, int}> $resources */
function expectOrganizationReadParity(Fixtures $fixtures, string $token, array $resources): void
{
    foreach ($resources as $resource => [$id, $hiddenId]) {
        expectPagedOrganizationList($fixtures, $resource, $token, $hiddenId);
        $arguments = ['filter' => ['name' => 'Missing ' . bin2hex(random_bytes(5))]];
        $rest = $fixtures->nativeReadAs('reader', $resource . '?' . http_build_query($arguments));
        expect($rest->status)->toBe(200)
            ->and(organizationContent(organizationCall($token, $resource, 'list', $arguments)))
            ->toBe($rest->json())->toBe(['data' => [], 'total' => 0]);
        expect(organizationContent(organizationCall($token, $resource, 'read', ['id' => $id])))
            ->toBe(organizationRead($resource, $id, 'reader'));

        foreach ([$hiddenId, 99999999] as $absent) {
            organizationError(
                organizationCall($token, $resource, 'read', ['id' => $absent]),
                $fixtures->nativeReadAs('reader', $resource . '/' . $absent),
                404,
            );
        }
    }
}

/** @param list<array{array<string, mixed>, list<array{string, string}>}> $changes */
function expectOrganizationTagUpdates(Fixtures $fixtures, string $token, string $resource, int $mcpId, int $restId, int $writer, array $changes): void
{
    foreach ($changes as [$change, $tags]) {
        $name = 'Updated ' . bin2hex(random_bytes(5));
        $fields = match ($resource) {
            'books' => ['description' => ' Updated description. ', 'default_template_id' => null, 'image' => null],
            'shelves' => ['description_html' => '<p>Updated <strong>description</strong>.</p>', 'image' => null],
            default => [],
        };
        $payload = ['name' => $name] + $change + $fields;
        $mcp = organizationContent(organizationCall($token, $resource, 'update', ['id' => $mcpId] + $payload));
        $rest = $fixtures->nativeAs('writer', 'PUT', $resource . '/' . $restId, $payload);
        expect($rest->status)->toBe(200)
            ->and(array_keys($mcp))->toBe(array_keys($rest->json()))
            ->and(Json::get($mcp, 'name'))->toBe($name)
            ->and(Json::get($mcp, 'id'))->toBe($mcpId);

        $mcpState = organizationRead($resource, $mcpId);
        $restState = organizationRead($resource, $restId);
        expect(organizationTags($mcpState))->toBe($tags)
            ->and(organizationTags($mcpState))->toBe(organizationTags($restState))
            ->and(Json::get($mcpState, 'updated_by.id'))->toBe($writer);

        if ($resource !== 'pages') {
            expect(Json::get($mcpState, 'description'))->toBe('Updated description.')
                ->and(Json::get($mcpState, 'description_html'))->toBe(Json::get($restState, 'description_html'))
                ->and(Json::get($mcpState, 'cover'))->toBeNull();
        }
    }
}

function expectShelfDeletion(Fixtures $fixtures, string $token, int $mcpId, int $restId, int $writer, int $first, int $hidden): void
{
    $links = organizationLinks($mcpId);
    $audit = organizationAudit('bookshelf', $mcpId);
    expect($audit)->toBe(organizationAudit('bookshelf', $restId));
    organizationDeleted(
        organizationCall($token, 'shelves', 'delete', ['id' => $mcpId]),
        $fixtures->nativeAs('writer', 'DELETE', 'shelves/' . $restId),
    );

    foreach ([$mcpId, $restId] as $id) {
        expect($fixtures->nativeReadAs('writer', 'shelves/' . $id)->status)->toBe(404)
            ->and(organizationLinks($id))->toBe($links)
            ->and(organizationAudit('bookshelf', $id))->toBe([...$audit, ['bookshelf_delete', $writer]]);
    }
    expect($fixtures->nativeReadAs('writer', 'books/' . $first)->status)->toBe(200)
        ->and($fixtures->nativeApi('GET', 'books/' . $hidden)->status)->toBe(200)
        ->and(array_column(Json::array(organizationRead('books', $first), 'shelves'), 'id'))
        ->not->toContain($mcpId, $restId);
}

function expectShelfLinkUpdates(Fixtures $fixtures, string $token, int $mcpId, int $restId, int $first, int $second, int $third, int $hidden): void
{
    foreach ([
        [['books' => [$third, $first, $second]], [$third, $first, $second]],
        [[], [$third, $first, $second]],
        [['books' => [$second, $third]], [$second, $third]],
        [['books' => []], []],
        [['books' => [$first]], [$first]],
    ] as [$change, $visible]) {
        $payload = ['name' => 'Ordered shelf ' . bin2hex(random_bytes(5))] + $change;
        $mcp = organizationContent(organizationCall($token, 'shelves', 'update', ['id' => $mcpId] + $payload));
        $rest = $fixtures->nativeAs('writer', 'PUT', 'shelves/' . $restId, $payload);
        expect($rest->status)->toBe(200)
            ->and(Json::get($mcp, 'id'))->toBe($mcpId)
            ->and(organizationBookIds($mcpId))->toBe($visible)
            ->and(organizationBookIds($mcpId))->toBe(organizationBookIds($restId))
            ->and(organizationLinks($mcpId))->toBe(organizationLinks($restId))
            ->and(array_column(organizationLinks($mcpId), 0))->toBe([...$visible, $hidden]);
    }
}

/** @return array<int, array{int, int, int, int, array<array-key, mixed>}> */
function seedOrganizationBookTrees(Fixtures $fixtures, int $mcpId, int $restId, int $kept): array
{
    $trees = [];

    foreach ([$mcpId, $restId] as $book) {
        /** @param array<string, mixed> $payload */
        $post = static function (string $resource, array $payload) use ($fixtures): int {
            $response = $fixtures->nativeAs('writer', 'POST', $resource, $payload);
            expect($response->status)->toBe(200);

            return Json::int($response->json(), 'id');
        };
        $chapter = $post('chapters', ['name' => 'Chapter to delete', 'book_id' => $book]);
        $nested = $post('pages', ['name' => 'Nested page to delete', 'chapter_id' => $chapter, 'html' => '<p>Nested.</p>']);
        $direct = $post('pages', ['name' => 'Direct page to delete', 'book_id' => $book, 'html' => '<p>Direct.</p>']);
        $shelf = $post('shelves', ['name' => 'Shelf to keep', 'books' => [$book, $kept]]);
        expect(organizationBookIds($shelf))->toBe([$book, $kept])
            ->and(Json::array(organizationRead('books', $book), 'contents'))->toHaveCount(2);
        $trees[$book] = [$chapter, $nested, $direct, $shelf, organizationLinks($shelf)];
    }

    return $trees;
}

/** @param array<string, mixed> $payload */
function expectOrganizationWriteErrors(Fixtures $fixtures, string $resource, int $target, array $payload, string $writerToken, string $readConsent, string $readerToken): void
{
    foreach ([
        ['create', 'POST', $resource, $payload, $payload],
        ['update', 'PUT', $resource . '/' . $target, ['id' => $target] + $payload, $payload],
        ['delete', 'DELETE', $resource . '/' . $target, ['id' => $target], []],
    ] as [$action, $method, $path, $arguments, $body]) {
        $refused = Mcp::callTool($readConsent, 'bookstack_' . $resource . '_' . $action, $arguments);
        expect($refused->status)->toBe(403)
            ->and($refused->header('WWW-Authenticate'))->toContain('error="insufficient_scope"');
        organizationError(
            organizationCall($readerToken, $resource, $action, $arguments),
            $fixtures->nativeAs('reader', $method, $path, $body),
            403,
        );
    }

    foreach ([
        ['create', 'POST', $resource, ['name' => ''], [], 422],
        ['update', 'PUT', $resource . '/' . $target, ['id' => $target, 'description' => str_repeat('x', 1901)], ['id'], 422],
        ['update', 'PUT', $resource . '/99999999', ['id' => 99999999] + $payload, ['id'], 404],
        ['delete', 'DELETE', $resource . '/99999999', ['id' => 99999999], ['id'], 404],
    ] as [$action, $method, $path, $arguments, $exclude, $status]) {
        organizationError(
            organizationCall($writerToken, $resource, $action, $arguments),
            $fixtures->nativeAs('writer', $method, $path, array_diff_key($arguments, array_fill_keys($exclude, true))),
            $status,
        );
    }
}

function expectOrganizationWriteRefusals(Fixtures $fixtures, int $book, string $writerToken, string $readConsent, string $readerToken): void
{
    foreach (['books' => 'book', 'shelves' => 'bookshelf'] as $resource => $type) {
        $extra = $resource === 'shelves' ? ['books' => [$book]] : [];
        $target = Json::int($fixtures->nativeAs('writer', 'POST', $resource, ['name' => 'Unchanged ' . $type] + $extra)->json(), 'id');
        $before = organizationRead($resource, $target);
        $audit = organizationAudit($type, $target);
        $links = $resource === 'shelves' ? organizationLinks($target) : [];
        $name = 'Refused ' . bin2hex(random_bytes(5));
        $payload = ['name' => $name] + ($resource === 'shelves' ? ['books' => []] : []);

        expectOrganizationWriteErrors($fixtures, $resource, $target, $payload, $writerToken, $readConsent, $readerToken);

        expect(organizationRead($resource, $target))->toBe($before)
            ->and(organizationAudit($type, $target))->toBe($audit)
            ->and(Json::get($fixtures->nativeReadAs('writer', $resource . '?' . http_build_query(['filter' => ['name' => $name]]))->json(), 'total'))->toBe(0);
        if ($resource === 'shelves') {
            expect(organizationLinks($target))->toBe($links);
        }
    }
}

function expectInvalidOrganizationArguments(string $token, int $id): void
{
    foreach (['books', 'shelves'] as $resource) {
        foreach ([
            ['list', ['unexpected' => true], 'has no "unexpected" argument'],
            ['read', ['id' => '1'], 'must be of type integer'],
            ['create', ['description' => 'Missing name.'], '"name" argument is required'],
            ['update', ['name' => 'Missing ID.'], '"id" argument is required'],
            ['delete', ['id' => $id, 'name' => 'Unexpected name.'], 'has no "name" argument'],
            ['create', ['name' => 'Invalid tag', 'tags' => [['name' => 'Kind', 'unexpected' => true]]], 'with the items or properties'],
            ['create', ['name' => 'Invalid cover', 'image' => 'cover.png'], '"image" argument must be of type null'],
        ] as [$action, $arguments, $message]) {
            $mcp = organizationCall($token, $resource, $action, $arguments);
            expect(Json::get($mcp, 'isError'))->toBeTrue()
                ->and(Json::string($mcp, 'content.0.text'))->toContain($message);
        }
    }
}

function expectInitialOrganizationTags(string $resource, int $mcpId, int $restId, int $writer): void
{
    $mcpCreated = organizationRead($resource, $mcpId);
    $restCreated = organizationRead($resource, $restId);
    expect(organizationTags($mcpCreated))->toBe([['Kind', 'Old'], ['Flag', '']])
        ->and(organizationTags($mcpCreated))->toBe(organizationTags($restCreated));

    foreach (['created_by', 'updated_by', 'owned_by'] as $identity) {
        expect(Json::get($mcpCreated, $identity . '.id'))->toBe($writer)
            ->and(Json::get($restCreated, $identity . '.id'))->toBe($writer);
    }
}
