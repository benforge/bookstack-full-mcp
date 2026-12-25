<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/*
 * The write cycle of pages: creation directly in a book and under a chapter,
 * update in place, then deletion to the recycle bin. Each MCP write has a twin
 * write through REST, with the native token of the same account. The checks
 * compare the effect of the two writes on the content, the recycle bin and
 * the audit log of BookStack.
 */

const HTTP_WRITE_HTML = '<p>Created from <strong>HTML</strong> by the HTTP checks.</p>';

const HTTP_WRITE_MARKDOWN = "# Markdown page\n\nCreated from *Markdown* by the HTTP checks.";

/**
 * The marker that makes the test theme stop the native publication of a draft.
 */
const HTTP_PUBLICATION_FAILURE = 'bsfm-http-publication-failure';

/**
 * @return array<array-key, mixed>
 */
function httpWriteResult(HttpResponse $response): array
{
    expect($response->status)->toBe(200);

    return Json::array($response->json(), 'result');
}

/**
 * The fields of a page that a write sets, read through REST as the writer.
 * The name is not in the list: the MCP page and its REST twin have distinct names.
 *
 * @return array<string, mixed>
 */
function httpWrittenPage(int $id): array
{
    $response = Fixtures::get()->nativeReadAs('writer', 'pages/' . $id);
    expect($response->status)->toBe(200);
    $page = $response->json();

    return [
        'book_id' => Json::get($page, 'book_id'),
        'chapter_id' => Json::get($page, 'chapter_id'),
        'draft' => Json::get($page, 'draft'),
        'template' => Json::get($page, 'template'),
        'revision_count' => Json::get($page, 'revision_count'),
        'editor' => Json::get($page, 'editor'),
        'html' => Json::get($page, 'html'),
        'raw_html' => Json::get($page, 'raw_html'),
        'markdown' => Json::get($page, 'markdown'),
        'created_by' => Json::get($page, 'created_by.id'),
        'updated_by' => Json::get($page, 'updated_by.id'),
        'owned_by' => Json::get($page, 'owned_by.id'),
    ];
}

function httpPageName(int $id): mixed
{
    return Json::get(Fixtures::get()->nativeReadAs('writer', 'pages/' . $id)->json(), 'name');
}

/**
 * The audit log entries of a page, in order: type and account.
 *
 * @return list<array{mixed, mixed}>
 */
function httpPageAudit(int $id): array
{
    $response = Fixtures::get()->nativeApi('GET', 'audit-log?' . http_build_query([
        'filter' => ['loggable_type' => 'page', 'loggable_id' => $id],
        'sort' => 'id',
    ]));
    expect($response->status)->toBe(200);

    return array_map(
        static fn (mixed $entry): array => [Json::get((array) $entry, 'type'), Json::get((array) $entry, 'user_id')],
        array_values(Json::array($response->json(), 'data')),
    );
}

/**
 * The recycle bin entries of a page, without their own IDs and dates.
 *
 * @return list<array<string, mixed>>
 */
function httpRecycleBin(int $id): array
{
    $response = Fixtures::get()->nativeApi('GET', 'recycle-bin?' . http_build_query([
        'filter' => ['deletable_type' => 'page', 'deletable_id' => $id],
    ]));
    expect($response->status)->toBe(200);

    return array_map(static fn (mixed $entry): array => [
        'deleted_by' => Json::get((array) $entry, 'deleted_by'),
        'book_id' => Json::get((array) $entry, 'deletable.book_id'),
        'chapter_id' => Json::get((array) $entry, 'deletable.chapter_id'),
        'draft' => Json::get((array) $entry, 'deletable.draft'),
        'revision_count' => Json::get((array) $entry, 'deletable.revision_count'),
        'updated_by' => Json::get((array) $entry, 'deletable.updated_by'),
        'parent' => [Json::get((array) $entry, 'deletable.parent.type'), Json::get((array) $entry, 'deletable.parent.id')],
    ], array_values(Json::array($response->json(), 'data')));
}

function httpPagesNamed(string $name): int
{
    $response = Fixtures::get()->nativeApi('GET', 'pages?' . http_build_query(['filter' => ['name' => $name]]));

    return Json::int($response->json(), 'total');
}

/**
 * The drafts that an account sees in the page list, without their IDs and dates.
 *
 * @return array<int, array<string, mixed>>
 */
function httpDrafts(string $account): array
{
    $fixtures = Fixtures::get();
    $response = $fixtures->nativeReadAs($account, 'pages?' . http_build_query([
        'filter' => ['draft' => 1, 'created_by' => $fixtures->userId($account)],
    ]));
    expect($response->status)->toBe(200);
    $drafts = [];

    foreach (Json::array($response->json(), 'data') as $draft) {
        $draft = (array) $draft;
        $drafts[Json::int($draft, 'id')] = array_intersect_key($draft, array_flip([
            'name', 'book_id', 'chapter_id', 'draft', 'template', 'revision_count', 'editor', 'created_by', 'updated_by', 'owned_by',
        ]));
    }

    return $drafts;
}

/**
 * Every page row under a parent, with its page data, read directly in the
 * database of the test instance and ordered by ID. The read includes the
 * drafts and the deleted pages, which the REST lists of BookStack do not show.
 *
 * @return list<array<string, mixed>>
 */
function httpPageRows(string $field, int $parent): array
{
    $rows = Database::rows('entities', ['type' => 'page', $field => $parent]);
    usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

    return array_map(static fn (array $row): array => $row + [
        'page_data' => Database::rows('entity_page_data', ['page_id' => Json::int($row, 'id')]),
    ], $rows);
}

/**
 * The number of page creations that the audit log gives to the account.
 */
function httpCreateCount(int $user): int
{
    $response = Fixtures::get()->nativeApi('GET', 'audit-log?' . http_build_query([
        'filter' => ['type' => 'page_create', 'user_id' => $user],
        'count' => 1,
    ]));

    return Json::int($response->json(), 'total');
}

/**
 * @return list<mixed>
 */
function httpContentIds(HttpResponse $response, string $path): array
{
    expect($response->status)->toBe(200);

    return array_map(static fn (mixed $item): mixed => Json::get((array) $item, 'id'), array_values(Json::array($response->json(), $path)));
}

it('creates a page directly in a book from HTML and a page under a chapter of a second book from Markdown, as REST does', function (): array {
    $fixtures = Fixtures::get();
    $writer = $fixtures->userId('writer');
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $pages = createPageWriteTwins($fixtures, $token, $suffix, $writer);

    $book = httpWrittenPage($pages['book']['mcp']);
    $chapter = httpWrittenPage($pages['chapter']['mcp']);
    $bookContents = httpContentIds($fixtures->nativeReadAs('writer', 'books/' . $fixtures->bookId()), 'contents');
    $chapterPages = httpContentIds($fixtures->nativeReadAs('writer', 'chapters/' . $fixtures->chapterId()), 'pages');

    expect($book['book_id'])->toBe($fixtures->bookId())
        ->and($book['chapter_id'])->not->toBe($fixtures->chapterId())
        ->and($bookContents)->toContain($pages['book']['mcp'])
        ->and($book['html'])->toContain('<strong>HTML</strong>')
        ->and($book['markdown'])->toBe('')
        ->and($chapter['book_id'])->toBe($fixtures->secondBookId())
        ->and($chapter['chapter_id'])->toBe($fixtures->chapterId())
        ->and($chapterPages)->toContain($pages['chapter']['mcp'])
        ->and($chapterPages)->not->toContain($pages['book']['mcp'])
        ->and($chapter['markdown'])->toBe(HTTP_WRITE_MARKDOWN)
        ->and($chapter['html'])->toContain('<em>Markdown</em>');

    expectPublishedPageOwnership($book, $chapter, $writer);

    return $pages;
});

it('updates each page in place, then sends it to the recycle bin, with one call per page and verb, as REST does', function (array $pages): void {
    /** @var array{book: array{mcp: int, rest: int}, chapter: array{mcp: int, rest: int}} $pages */
    $fixtures = Fixtures::get();
    $writer = $fixtures->userId('writer');
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $parents = updatePageWriteTwins($fixtures, $token, $suffix, $writer, $pages);

    expect(httpWrittenPage($pages['book']['mcp'])['html'])->toContain('Updated from <strong>HTML</strong>.')
        // The global middleware of BookStack trims the input strings of REST.
        ->and(httpWrittenPage($pages['chapter']['mcp'])['markdown'])->toBe('Updated from *Markdown*.');

    deletePageWriteTwins($fixtures, $token, $writer, $pages, $parents);
})->depends('it creates a page directly in a book from HTML and a page under a chapter of a second book from Markdown, as REST does');

it('refuses every write with a read-only consent, without a change or a disclosure', function (): void {
    $fixtures = Fixtures::get();
    $writer = $fixtures->userId('writer');
    $suffix = bin2hex(random_bytes(4));
    $target = Json::int($fixtures->nativeAs('writer', 'POST', 'pages', [
        'book_id' => $fixtures->bookId(),
        'name' => 'Read-only consent target ' . $suffix,
        'html' => '<p>Kept content ' . $suffix . '</p>',
    ])->json(), 'id');
    $before = httpWrittenPage($target);
    $drafts = httpDrafts('writer');
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $refusedName = 'Refused with read consent ' . $suffix;

    expectReadConsentPageRefusals($token, $fixtures->bookId(), $target, $refusedName, $suffix);

    expect(httpWrittenPage($target))->toBe($before)
        ->and(httpPageName($target))->toBe('Read-only consent target ' . $suffix)
        ->and(httpPageAudit($target))->toBe([['page_create', $writer]])
        ->and(httpRecycleBin($target))->toBe([])
        ->and(httpPagesNamed($refusedName))->toBe(0)
        ->and(httpDrafts('writer'))->toBe($drafts);
});

it('refuses the writes of an account without the BookStack right as REST does, without a change or a disclosure', function (): void {
    $fixtures = Fixtures::get();
    $writer = $fixtures->userId('writer');
    $suffix = bin2hex(random_bytes(4));
    $target = Json::int($fixtures->nativeAs('writer', 'POST', 'pages', [
        'book_id' => $fixtures->bookId(),
        'name' => 'Visible target ' . $suffix,
        'html' => '<p>Kept content ' . $suffix . '</p>',
    ])->json(), 'id');
    $hidden = $fixtures->pageId('writer_only');
    $before = [$target => httpWrittenPage($target), $hidden => httpWrittenPage($hidden)];
    $auditBefore = [$target => httpPageAudit($target), $hidden => httpPageAudit($hidden)];
    $token = OAuth::token('reader', OAuth::WRITE)->accessToken;
    $refusedName = 'Refused for the reader ' . $suffix;
    expectPagePermissionRefusals($fixtures, $token, $target, $hidden, $refusedName);

    expect(httpWrittenPage($target))->toBe($before[$target])
        ->and(httpWrittenPage($hidden))->toBe($before[$hidden])
        ->and(httpPageName($target))->toBe('Visible target ' . $suffix)
        ->and(httpPageAudit($target))->toBe($auditBefore[$target])
        ->and(httpPageAudit($target))->toBe([['page_create', $writer]])
        ->and(httpPageAudit($hidden))->toBe($auditBefore[$hidden])
        ->and(httpRecycleBin($target))->toBe([])
        ->and(httpRecycleBin($hidden))->toBe([])
        ->and(httpPagesNamed($refusedName))->toBe(0)
        ->and(httpDrafts('reader'))->toBe([]);
});

it('refuses a page creation in a hidden book and under a hidden chapter as REST does, without a page row, a draft row, an event or a disclosure', function (): void {
    $fixtures = Fixtures::get();
    $writer = $fixtures->userId('writer');
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    // The page field of the parent and the book that holds the parent.
    $cases = [
        'book' => ['book_id', ['html' => '<p>Refused.</p>'], null],
        'chapter' => ['chapter_id', ['markdown' => 'Refused.'], $fixtures->bookId()],
    ];

    foreach ($cases as $type => [$field, $content, $book]) {
        expectHiddenParentWriteRefusal($fixtures, $type, $field, $content, $book, $suffix, $writer, $token);
    }
});

it('updates and deletes the own pages of an account with the own rights only, and refuses both on the visible page of another account, as REST does', function (): void {
    $fixtures = Fixtures::get();
    $owner = $fixtures->userId('owner');
    $writer = $fixtures->userId('writer');
    $token = OAuth::token('owner', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $create = static fn (string $account, string $name): int => Json::int($fixtures->nativeAs($account, 'POST', 'pages', [
        'book_id' => $fixtures->bookId(),
        'name' => $name,
        'html' => '<p>Kept content ' . $suffix . '</p>',
    ])->json(), 'id');
    $own = ['mcp' => $create('owner', 'Own MCP page ' . $suffix), 'rest' => $create('owner', 'Own REST page ' . $suffix)];
    $other = $create('writer', 'Other account page ' . $suffix);
    $before = httpWrittenPage($other);
    $auditBefore = httpPageAudit($other);
    $change = ['html' => '<p>Updated by the owner.</p>'];

    expectOwnerPageUpdate($fixtures, $token, $own, $owner, $suffix, $change);

    expectOtherOwnerPageRefusal($fixtures, $token, $other, $writer, $suffix, $change, $before, $auditBefore);

    expectOwnerPageDeletion($fixtures, $token, $own, $owner);
});

it('leaves the same state as REST after a failed native publication of the draft', function (): void {
    $fixtures = Fixtures::get();
    $writer = $fixtures->userId('writer');
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $input = ['book_id' => $fixtures->bookId(), 'html' => '<p>' . HTTP_PUBLICATION_FAILURE . ' ' . $suffix . '</p>'];
    $createsBefore = httpCreateCount($writer);

    $drafts = httpDrafts('writer');
    $mcp = Mcp::callTool($token, 'bookstack_pages_create', $input + ['name' => 'MCP failed publication ' . $suffix]);
    $mcpDrafts = array_diff_key(httpDrafts('writer'), $drafts);
    $drafts = httpDrafts('writer');
    $rest = $fixtures->nativeAs('writer', 'POST', 'pages', $input + ['name' => 'REST failed publication ' . $suffix]);
    $restDrafts = array_diff_key(httpDrafts('writer'), $drafts);
    $result = httpWriteResult($mcp);

    expectFailedPublicationState($fixtures, $mcp, $rest, $result, $mcpDrafts, $restDrafts, $writer, $suffix, $createsBefore);
});

/** @return array<string, array{mcp: int, rest: int}> */
function createPageWriteTwins(Fixtures $fixtures, string $token, string $suffix, int $writer): array
{
    $inputs = [
        'book' => ['book_id' => $fixtures->bookId(), 'html' => HTTP_WRITE_HTML],
        'chapter' => ['chapter_id' => $fixtures->chapterId(), 'markdown' => HTTP_WRITE_MARKDOWN],
    ];
    $pages = [];

    foreach ($inputs as $parent => $input) {
        $mcpName = sprintf('MCP %s write %s', $parent, $suffix);
        $mcp = httpWriteResult(Mcp::callTool($token, 'bookstack_pages_create', $input + ['name' => $mcpName]));
        $rest = $fixtures->nativeAs('writer', 'POST', 'pages', $input + ['name' => sprintf('REST %s write %s', $parent, $suffix)]);
        $mcpId = Json::int($mcp, 'structuredContent.id');
        $restId = Json::int($rest->json(), 'id');

        expect(Json::get($mcp, 'isError'))->toBeFalse()
            ->and($rest->status)->toBe(200)
            ->and(Json::get($mcp, 'structuredContent.name'))->toBe($mcpName)
            ->and(httpPageName($mcpId))->toBe($mcpName)
            ->and(httpWrittenPage($mcpId))->toBe(httpWrittenPage($restId))
            ->and(httpPageAudit($mcpId))->toBe([['page_create', $writer]])
            ->and(httpPageAudit($restId))->toBe([['page_create', $writer]]);

        $pages[$parent] = ['mcp' => $mcpId, 'rest' => $restId];
    }

    return $pages;
}

/**
 * @param array{book: array{mcp: int, rest: int}, chapter: array{mcp: int, rest: int}} $pages
 * @return array<string, array{mixed, mixed}>
 */
function updatePageWriteTwins(Fixtures $fixtures, string $token, string $suffix, int $writer, array $pages): array
{
    $changes = [
        'book' => ['html' => '<p>Updated from <strong>HTML</strong>.</p>'],
        'chapter' => ['markdown' => "Updated from *Markdown*.\n"],
    ];
    $parents = [];
    foreach ($changes as $parent => $change) {
        ['mcp' => $mcpId, 'rest' => $restId] = $pages[$parent];
        $before = httpWrittenPage($mcpId);
        $mcpName = sprintf('MCP %s updated %s', $parent, $suffix);
        $mcp = httpWriteResult(Mcp::callTool($token, 'bookstack_pages_update', ['id' => $mcpId, 'name' => $mcpName] + $change));
        $rest = $fixtures->nativeAs('writer', 'PUT', 'pages/' . $restId, ['name' => sprintf('REST %s updated %s', $parent, $suffix)] + $change);
        $after = httpWrittenPage($mcpId);

        expect(Json::get($mcp, 'isError'))->toBeFalse()
            ->and($rest->status)->toBe(200)
            ->and(Json::get($mcp, 'structuredContent.id'))->toBe($mcpId)
            ->and(Json::get($rest->json(), 'id'))->toBe($restId)
            ->and(httpPageName($mcpId))->toBe($mcpName)
            ->and($after)->toBe(httpWrittenPage($restId))
            ->and([$after['book_id'], $after['chapter_id']])->toBe([$before['book_id'], $before['chapter_id']])
            ->and($after['revision_count'])->toBe(2)
            ->and($after['updated_by'])->toBe($writer)
            ->and($after['html'])->not->toBe($before['html']);

        $parents[$parent] = [$after['book_id'], $after['chapter_id']];
    }
    return $parents;
}

/**
 * @param array<string, array{mcp: int, rest: int}> $pages
 * @param array<string, array{mixed, mixed}> $parents
 */
function deletePageWriteTwins(Fixtures $fixtures, string $token, int $writer, array $pages, array $parents): void
{
    foreach ($pages as $parent => ['mcp' => $mcpId, 'rest' => $restId]) {
        $mcp = Mcp::callTool($token, 'bookstack_pages_delete', ['id' => $mcpId]);
        $result = httpWriteResult($mcp);
        $rest = $fixtures->nativeAs('writer', 'DELETE', 'pages/' . $restId);
        $bin = httpRecycleBin($mcpId);

        expect(Json::get($result, 'isError'))->toBeFalse()
            ->and(Json::get($result, 'structuredContent'))->toBeNull()
            ->and(Json::string($result, 'content.0.text'))->toBe('Done.')
            ->and([$rest->status, $rest->body])->toBe([204, ''])
            ->and($fixtures->nativeReadAs('writer', 'pages/' . $mcpId)->status)->toBe(404)
            ->and($fixtures->nativeReadAs('writer', 'pages/' . $restId)->status)->toBe(404)
            ->and($bin)->toHaveCount(1)
            ->and($bin)->toBe(httpRecycleBin($restId))
            ->and($bin[0]['deleted_by'] ?? null)->toBe($writer)
            ->and([$bin[0]['book_id'] ?? null, $bin[0]['chapter_id'] ?? null])->toBe($parents[$parent])
            ->and(httpPageAudit($mcpId))->toBe([['page_create', $writer], ['page_update', $writer], ['page_delete', $writer]])
            ->and(httpPageAudit($restId))->toBe(httpPageAudit($mcpId));
    }
}

function expectReadConsentPageRefusals(string $token, int $book, int $target, string $refusedName, string $suffix): void
{
    foreach ([
        ['bookstack_pages_create', ['book_id' => $book, 'name' => $refusedName, 'html' => '<p>Refused.</p>']],
        ['bookstack_pages_update', ['id' => $target, 'name' => $refusedName]],
        ['bookstack_pages_delete', ['id' => $target]],
    ] as [$tool, $arguments]) {
        $response = Mcp::callTool($token, $tool, $arguments);

        expect($response->status)->toBe(403)
            ->and($response->header('WWW-Authenticate'))->toContain('error="insufficient_scope"')->toContain('scope="mcp:read mcp:write"')
            ->and($response->body)->not->toContain($suffix);
    }
}

function expectPagePermissionRefusals(Fixtures $fixtures, string $token, int $target, int $hidden, string $refusedName): void
{
    $cases = [
        'create in a book' => ['bookstack_pages_create', 'POST', 'pages', ['book_id' => $fixtures->bookId(), 'name' => $refusedName, 'html' => '<p>Refused.</p>'], 403],
        'create under a chapter' => ['bookstack_pages_create', 'POST', 'pages', ['chapter_id' => $fixtures->chapterId(), 'name' => $refusedName, 'markdown' => 'Refused.'], 403],
        'update a visible page' => ['bookstack_pages_update', 'PUT', 'pages/' . $target, ['id' => $target, 'name' => $refusedName], 403],
        'delete a visible page' => ['bookstack_pages_delete', 'DELETE', 'pages/' . $target, ['id' => $target], 403],
        'update a hidden page' => ['bookstack_pages_update', 'PUT', 'pages/' . $hidden, ['id' => $hidden, 'name' => $refusedName], 404],
        'delete a hidden page' => ['bookstack_pages_delete', 'DELETE', 'pages/' . $hidden, ['id' => $hidden], 404],
    ];

    foreach ($cases as $case => [$tool, $method, $path, $arguments, $status]) {
        $mcp = Mcp::callTool($token, $tool, $arguments);
        $rest = $fixtures->nativeAs('reader', $method, $path, array_diff_key($arguments, ['id' => true]));
        $result = httpWriteResult($mcp);

        expect($rest->status)->toBe($status, $case)
            ->and(Json::get($result, 'isError'))->toBeTrue()
            ->and(Json::get($result, 'structuredContent'))->toBeNull()
            ->and(Json::string($result, 'content.0.text'))
            ->toBe(sprintf('BookStack returned HTTP %d: %s', $status, Json::string($rest->json(), 'error.message')))
            ->and($mcp->body)->not->toContain('Writer only')
            ->and($mcp->body)->not->toContain('Kept content');
    }
}

/**
 * @param array<string, string> $content
 * @return array{int, string, string, list<array<array-key, mixed>>, array<string, mixed>, array<int, array<string, mixed>>, int, array{mcp: string, rest: string}, HttpResponse, HttpResponse, array<array-key, mixed>}
 */
function tryPageWriteInHiddenParent(Fixtures $fixtures, string $type, string $field, array $content, string $suffix, int $writer, string $token): array
{
    $parent = $fixtures->hiddenParentId($type);
    $path = $type . 's/' . $parent;
    $parentName = Json::string($fixtures->nativeApi('GET', $path)->json(), 'name');
    $parentRows = array_map(
        static fn (array $row): array => [$row['id'], $row['name'], $row['book_id'], $row['deleted_at']],
        Database::rows('entities', ['type' => $type, 'id' => $parent]),
    );
    $rows = ['before' => httpPageRows($field, $parent)];
    $drafts = httpDrafts('writer');
    $creates = httpCreateCount($writer);
    $names = ['mcp' => sprintf('MCP hidden %s %s', $type, $suffix), 'rest' => sprintf('REST hidden %s %s', $type, $suffix)];
    $input = [$field => $parent] + $content;

    $mcp = Mcp::callTool($token, 'bookstack_pages_create', $input + ['name' => $names['mcp']]);
    $rows['after the MCP refusal'] = httpPageRows($field, $parent);
    $rest = $fixtures->nativeAs('writer', 'POST', 'pages', $input + ['name' => $names['rest']]);
    $rows['after the REST refusal'] = httpPageRows($field, $parent);
    $result = httpWriteResult($mcp);

    return [$parent, $path, $parentName, $parentRows, $rows, $drafts, $creates, $names, $mcp, $rest, $result];
}

/** @param array<string, string> $content */
function expectHiddenParentWriteRefusal(Fixtures $fixtures, string $type, string $field, array $content, ?int $book, string $suffix, int $writer, string $token): void
{
        [$parent, $path, $parentName, $parentRows, $rows, $drafts, $creates, $names, $mcp, $rest, $result] = tryPageWriteInHiddenParent($fixtures, $type, $field, $content, $suffix, $writer, $token);

    expect(Json::get($result, 'isError'))->toBeTrue($type)
        ->and(Json::get($result, 'structuredContent'))->toBeNull()
        ->and(Json::string($result, 'content.0.text'))
        ->toBe('BookStack returned HTTP 404: ' . Json::string($rest->json(), 'error.message'))
        ->and($mcp->body)->not->toContain($parentName)
        ->and($mcp->body)->not->toContain($suffix)
        ->and($rest->status)->toBe(404, $type)
        ->and(httpPagesNamed($names['mcp']))->toBe(0)
        ->and(httpPagesNamed($names['rest']))->toBe(0)
        ->and(httpDrafts('writer'))->toBe($drafts)
        ->and(httpCreateCount($writer))->toBe($creates)
        // The writer does not see the parent, so BookStack does not find it.
        ->and($fixtures->nativeReadAs('writer', $path)->status)->toBe(404, $type)
        // The direct reads target the hidden parent of the fixtures, and only this parent.
        ->and($parentRows)->toBe([[$parent, $parentName, $book, null]], $type)
        ->and($rows['after the MCP refusal'])->toBe($rows['before'], sprintf('Page rows of the hidden %s after the MCP refusal', $type))
        ->and($rows['after the REST refusal'])->toBe($rows['before'], sprintf('Page rows of the hidden %s after the REST refusal', $type));
}

/**
 * @param array{mcp: int, rest: int} $own
 * @param array{html: string} $change
 */
function expectOwnerPageUpdate(Fixtures $fixtures, string $token, array $own, int $owner, string $suffix, array $change): void
{
    $mcp = httpWriteResult(Mcp::callTool($token, 'bookstack_pages_update', ['id' => $own['mcp'], 'name' => 'Own MCP updated ' . $suffix] + $change));
    $rest = $fixtures->nativeAs('owner', 'PUT', 'pages/' . $own['rest'], ['name' => 'Own REST updated ' . $suffix] + $change);
    $updated = httpWrittenPage($own['mcp']);

    expect(Json::get($mcp, 'isError'))->toBeFalse()
        ->and(Json::get($mcp, 'structuredContent.id'))->toBe($own['mcp'])
        ->and($rest->status)->toBe(200)
        ->and(httpPageName($own['mcp']))->toBe('Own MCP updated ' . $suffix)
        ->and($updated)->toBe(httpWrittenPage($own['rest']))
        ->and($updated['revision_count'])->toBe(2)
        ->and([$updated['created_by'], $updated['updated_by'], $updated['owned_by']])->toBe([$owner, $owner, $owner]);
}

/**
 * @param array{html: string} $change
 * @param array<string, mixed> $before
 * @param list<array{mixed, mixed}> $auditBefore
 */
function expectOtherOwnerPageRefusal(Fixtures $fixtures, string $token, int $other, int $writer, string $suffix, array $change, array $before, array $auditBefore): void
{
    $refusedName = 'Refused for the owner ' . $suffix;

    foreach ([
        'update the page of another account' => ['bookstack_pages_update', 'PUT', ['id' => $other, 'name' => $refusedName] + $change],
        'delete the page of another account' => ['bookstack_pages_delete', 'DELETE', ['id' => $other]],
    ] as $case => [$tool, $method, $arguments]) {
        $mcp = Mcp::callTool($token, $tool, $arguments);
        $rest = $fixtures->nativeAs('owner', $method, 'pages/' . $other, array_diff_key($arguments, ['id' => true]));
        $result = httpWriteResult($mcp);

        expect(Json::get($result, 'isError'))->toBeTrue($case)
            ->and(Json::get($result, 'structuredContent'))->toBeNull()
            ->and(Json::string($result, 'content.0.text'))
            ->toBe('BookStack returned HTTP 403: ' . Json::string($rest->json(), 'error.message'))
            ->and($mcp->body)->not->toContain('Kept content')
            ->and($rest->status)->toBe(403, $case);
    }

    expect(httpWrittenPage($other))->toBe($before)
        ->and(httpPageName($other))->toBe('Other account page ' . $suffix)
        ->and(httpPageAudit($other))->toBe($auditBefore)
        ->and(httpPageAudit($other))->toBe([['page_create', $writer]])
        ->and(httpRecycleBin($other))->toBe([])
        ->and(httpPagesNamed($refusedName))->toBe(0)
        // The owner sees the page of the other account.
        ->and($fixtures->nativeReadAs('owner', 'pages/' . $other)->status)->toBe(200);
}

/** @param array{mcp: int, rest: int} $own */
function expectOwnerPageDeletion(Fixtures $fixtures, string $token, array $own, int $owner): void
{
    $mcp = httpWriteResult(Mcp::callTool($token, 'bookstack_pages_delete', ['id' => $own['mcp']]));
    $rest = $fixtures->nativeAs('owner', 'DELETE', 'pages/' . $own['rest']);
    $bin = httpRecycleBin($own['mcp']);

    expect(Json::get($mcp, 'isError'))->toBeFalse()
        ->and(Json::string($mcp, 'content.0.text'))->toBe('Done.')
        ->and([$rest->status, $rest->body])->toBe([204, ''])
        ->and($fixtures->nativeReadAs('owner', 'pages/' . $own['mcp'])->status)->toBe(404)
        ->and($fixtures->nativeReadAs('owner', 'pages/' . $own['rest'])->status)->toBe(404)
        ->and($bin)->toHaveCount(1)
        ->and($bin)->toBe(httpRecycleBin($own['rest']))
        ->and($bin[0]['deleted_by'] ?? null)->toBe($owner)
        ->and(httpPageAudit($own['mcp']))->toBe([['page_create', $owner], ['page_update', $owner], ['page_delete', $owner]])
        ->and(httpPageAudit($own['rest']))->toBe(httpPageAudit($own['mcp']));
}

/**
 * @param array<array-key, mixed> $result
 * @param array<int, array<string, mixed>> $mcpDrafts
 * @param array<int, array<string, mixed>> $restDrafts
 */
function expectFailedPublicationState(Fixtures $fixtures, HttpResponse $mcp, HttpResponse $rest, array $result, array $mcpDrafts, array $restDrafts, int $writer, string $suffix, int $createsBefore): void
{
    expect($rest->status)->toBe(500)
        ->and(Json::get($result, 'isError'))->toBeTrue()
        ->and(Json::get($result, 'structuredContent'))->toBeNull()
        ->and(Json::string($result, 'content.0.text'))
        ->toBe('BookStack returned HTTP 500: ' . Json::string($rest->json(), 'error.message'))
        ->and($mcp->body)->not->toContain('stops this publication')
        ->and($mcp->body)->not->toContain($suffix)
        // BookStack saves the draft, then fails to publish it. The draft stays.
        ->and($mcpDrafts)->toHaveCount(1)
        ->and(array_values($mcpDrafts))->toBe(array_values($restDrafts))
        ->and(array_values($mcpDrafts)[0]['name'] ?? null)->not->toContain($suffix)
        ->and(array_values($mcpDrafts)[0]['book_id'] ?? null)->toBe($fixtures->bookId())
        ->and(array_values($mcpDrafts)[0]['created_by'] ?? null)->toBe($writer)
        ->and(httpPagesNamed('MCP failed publication ' . $suffix))->toBe(0)
        ->and(httpPagesNamed('REST failed publication ' . $suffix))->toBe(0)
        ->and(httpCreateCount($writer))->toBe($createsBefore);
}

/**
 * @param array<string, mixed> $book
 * @param array<string, mixed> $chapter
 */
function expectPublishedPageOwnership(array $book, array $chapter, int $writer): void
{
    foreach ([$book, $chapter] as $page) {
        expect($page['draft'])->toBeFalse()
            ->and($page['revision_count'])->toBe(1)
            ->and([$page['created_by'], $page['updated_by'], $page['owned_by']])->toBe([$writer, $writer, $writer]);
    }
}
