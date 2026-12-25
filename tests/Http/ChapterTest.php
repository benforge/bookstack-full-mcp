<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/*
 * The chapter cycle: list, read, creation with tags, update of the fields and
 * the tags, then deletion with the pages of the chapter. Each MCP call has a
 * twin REST call, with the native token of the same account. The checks
 * compare the results, the content, the recycle bin and the audit log of
 * BookStack.
 */

/**
 * @return array<array-key, mixed>
 */
function httpChapterResult(HttpResponse $response): array
{
    expect($response->status)->toBe(200);

    return Json::array($response->json(), 'result');
}

/**
 * The fields of a chapter that a write sets, read through REST as the writer.
 * The name, the slug and the priority are not in the list: the MCP chapter and
 * its REST twin have distinct names, and the second one comes after the first.
 *
 * @return array<string, mixed>
 */
function httpChapterState(int $id): array
{
    $response = Fixtures::get()->nativeReadAs('writer', 'chapters/' . $id);
    expect($response->status)->toBe(200);
    $chapter = $response->json();

    return [
        'book_id' => Json::get($chapter, 'book_id'),
        'description' => Json::get($chapter, 'description'),
        'description_html' => Json::get($chapter, 'description_html'),
        'default_template_id' => Json::get($chapter, 'default_template_id'),
        'tags' => array_map(
            static fn (mixed $tag): array => [Json::get((array) $tag, 'name'), Json::get((array) $tag, 'value')],
            array_values(Json::array($chapter, 'tags')),
        ),
        'pages' => count(Json::array($chapter, 'pages')),
        'created_by' => Json::get($chapter, 'created_by.id'),
        'updated_by' => Json::get($chapter, 'updated_by.id'),
        'owned_by' => Json::get($chapter, 'owned_by.id'),
    ];
}

function httpChapterName(int $id): mixed
{
    return Json::get(Fixtures::get()->nativeReadAs('writer', 'chapters/' . $id)->json(), 'name');
}

/**
 * The audit log entries of a chapter or a page, in order: type and account.
 *
 * @return list<array{mixed, mixed}>
 */
function httpEntityAudit(string $type, int $id): array
{
    $response = Fixtures::get()->nativeApi('GET', 'audit-log?' . http_build_query([
        'filter' => ['loggable_type' => $type, 'loggable_id' => $id],
        'sort' => 'id',
    ]));
    expect($response->status)->toBe(200);

    return array_map(
        static fn (mixed $entry): array => [Json::get((array) $entry, 'type'), Json::get((array) $entry, 'user_id')],
        array_values(Json::array($response->json(), 'data')),
    );
}

/**
 * The recycle bin entries of a chapter or a page, without their own IDs and dates.
 *
 * @return list<array<string, mixed>>
 */
function httpEntityRecycleBin(string $type, int $id): array
{
    $response = Fixtures::get()->nativeApi('GET', 'recycle-bin?' . http_build_query([
        'filter' => ['deletable_type' => $type, 'deletable_id' => $id],
    ]));
    expect($response->status)->toBe(200);

    return array_map(static fn (mixed $entry): array => [
        'deleted_by' => Json::get((array) $entry, 'deleted_by'),
        'book_id' => Json::get((array) $entry, 'deletable.book_id'),
        'pages_count' => Json::get((array) $entry, 'deletable.pages_count'),
        'parent' => [Json::get((array) $entry, 'deletable.parent.type'), Json::get((array) $entry, 'deletable.parent.id')],
    ], array_values(Json::array($response->json(), 'data')));
}

function httpChaptersNamed(string $name): int
{
    $response = Fixtures::get()->nativeApi('GET', 'chapters?' . http_build_query(['filter' => ['name' => $name]]));

    return Json::int($response->json(), 'total');
}

/**
 * The page rows of a chapter, read in the database of the test instance: book,
 * chapter and deletion state. The read includes the deleted pages, which the
 * REST lists of BookStack do not show.
 *
 * @return list<array{mixed, mixed, bool}>
 */
function httpChapterPageRows(int $chapter): array
{
    $rows = Database::rows('entities', ['type' => 'page', 'chapter_id' => $chapter]);
    usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

    return array_map(static fn (array $row): array => [$row['book_id'], $row['chapter_id'], $row['deleted_at'] !== null], $rows);
}

it('lists and reads chapters as REST does, with an empty list and without the hidden chapter', function (): void {
    $fixtures = Fixtures::get();
    $chapter = $fixtures->chapterId();
    $hidden = $fixtures->hiddenParentId('chapter');
    $lists = [
        'the default list' => [],
        'a filtered and sorted list' => ['filter' => ['book_id' => $fixtures->secondBookId()], 'sort' => '-id', 'count' => 50, 'offset' => 0],
        'a list without a result' => ['filter' => ['name' => 'No chapter has this name ' . bin2hex(random_bytes(4))]],
    ];

    foreach (['writer', 'reader'] as $account) {
        $token = OAuth::token($account, OAuth::READ)->accessToken;
        expectChapterListParity($fixtures, $account, $token, $chapter, $hidden, $lists);
        expectChapterReadParity($fixtures, $account, $token, $chapter, $hidden);
    }
});

it('creates a chapter with tags from HTML and from plain text, then updates its fields and tags, as REST does', function (): array {
    $fixtures = Fixtures::get();
    $writer = $fixtures->userId('writer');
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $inputs = chapterCreationInputs($fixtures);
    $chapters = createChapterTwins($fixtures, $token, $suffix, $writer, $inputs);

    expectChapterDescriptions($chapters['html']['mcp'], $chapters['plain']['mcp']);

    updateChapterTwins($fixtures, $token, $suffix, $writer, $chapters);

    return $chapters;
});

it('sends a chapter and its pages to the recycle bin, with one deletion, as REST does', function (array $chapters): void {
    /** @var array{html: array{mcp: int, rest: int}, plain: array{mcp: int, rest: int}} $chapters */
    $fixtures = Fixtures::get();
    $writer = $fixtures->userId('writer');
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));

    foreach ($chapters as $case => ['mcp' => $mcpId, 'rest' => $restId]) {
        $book = httpChapterState($mcpId)['book_id'];
        $pages = seedPagesForChapterDeletion($fixtures, $mcpId, $restId, $case, $suffix);
        expectChapterDeletion($fixtures, $case, $token, $writer, $book, $mcpId, $restId, $pages);
    }
})->depends('it creates a chapter with tags from HTML and from plain text, then updates its fields and tags, as REST does');

it('refuses every chapter write with a read-only consent, without a change or a disclosure', function (): void {
    $fixtures = Fixtures::get();
    $writer = $fixtures->userId('writer');
    $suffix = bin2hex(random_bytes(4));
    $target = Json::int($fixtures->nativeAs('writer', 'POST', 'chapters', [
        'book_id' => $fixtures->bookId(),
        'name' => 'Read-only consent chapter ' . $suffix,
        'description' => 'Kept description ' . $suffix,
    ])->json(), 'id');
    $before = httpChapterState($target);
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $refusedName = 'Refused chapter with read consent ' . $suffix;

    expectReadConsentChapterRefusals($fixtures, $token, $target, $refusedName, $suffix);

    expect(httpChapterState($target))->toBe($before)
        ->and(httpChapterName($target))->toBe('Read-only consent chapter ' . $suffix)
        ->and(httpEntityAudit('chapter', $target))->toBe([['chapter_create', $writer]])
        ->and(httpEntityRecycleBin('chapter', $target))->toBe([])
        ->and(httpChaptersNamed($refusedName))->toBe(0);
});

it('refuses the chapter writes of an account without the BookStack right as REST does, without a change or a disclosure', function (): void {
    $fixtures = Fixtures::get();
    $writer = $fixtures->userId('writer');
    $suffix = bin2hex(random_bytes(4));
    $target = Json::int($fixtures->nativeAs('writer', 'POST', 'chapters', [
        'book_id' => $fixtures->bookId(),
        'name' => 'Visible chapter ' . $suffix,
        'description' => 'Kept description ' . $suffix,
        'tags' => [['name' => 'Kept', 'value' => $suffix]],
    ])->json(), 'id');
    $hidden = $fixtures->hiddenParentId('chapter');
    $hiddenRows = Database::rows('entities', ['type' => 'chapter', 'id' => $hidden]);
    $before = httpChapterState($target);
    $token = OAuth::token('reader', OAuth::WRITE)->accessToken;
    $refusedName = 'Refused chapter for the reader ' . $suffix;
    expectChapterPermissionRefusals($fixtures, $token, $target, $hidden, $refusedName);

    expect(httpChapterState($target))->toBe($before)
        ->and($before['tags'])->toBe([['Kept', $suffix]])
        ->and(httpChapterName($target))->toBe('Visible chapter ' . $suffix)
        ->and(httpEntityAudit('chapter', $target))->toBe([['chapter_create', $writer]])
        ->and(httpEntityRecycleBin('chapter', $target))->toBe([])
        ->and(Database::rows('entities', ['type' => 'chapter', 'id' => $hidden]))->toBe($hiddenRows)
        ->and(httpEntityRecycleBin('chapter', $hidden))->toBe([])
        ->and(httpChaptersNamed($refusedName))->toBe(0);
});

it('refuses invalid chapter inputs and missing parents as REST does, without a change', function (): void {
    $fixtures = Fixtures::get();
    $writer = $fixtures->userId('writer');
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $target = Json::int($fixtures->nativeAs('writer', 'POST', 'chapters', [
        'book_id' => $fixtures->bookId(),
        'name' => 'Invalid input target ' . $suffix,
    ])->json(), 'id');
    $before = httpChapterState($target);
    $refusedName = 'Refused chapter input ' . $suffix;
    expectInvalidChapterRefusals($fixtures, $token, $target, $refusedName);

    expect(httpChapterState($target))->toBe($before)
        ->and(httpChapterName($target))->toBe('Invalid input target ' . $suffix)
        ->and(httpEntityAudit('chapter', $target))->toBe([['chapter_create', $writer]])
        ->and(httpChaptersNamed($refusedName))->toBe(0)
        ->and(httpChaptersNamed($refusedName . str_repeat('x', 256)))->toBe(0);
});

it('removes all tags of a chapter with an empty list, as REST does', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $tagged = static fn (string $twin): int => Json::int($fixtures->nativeAs('writer', 'POST', 'chapters', [
        'book_id' => $fixtures->bookId(),
        'name' => sprintf('%s tagged chapter %s', $twin, $suffix),
        'tags' => [['name' => 'Kind', 'value' => 'Test'], ['name' => 'Flag']],
    ])->json(), 'id');
    $ids = ['mcp' => $tagged('mcp'), 'rest' => $tagged('rest')];

    $mcp = httpChapterResult(Mcp::callTool($token, 'bookstack_chapters_update', ['id' => $ids['mcp'], 'tags' => []]));
    $rest = $fixtures->nativeAs('writer', 'PUT', 'chapters/' . $ids['rest'], ['tags' => []]);

    expect(Json::get($mcp, 'isError'))->toBeFalse()
        ->and($rest->status)->toBe(200)
        ->and(Json::get($mcp, 'structuredContent.tags'))->toBe([])
        ->and(Json::get($rest->json(), 'tags'))->toBe([])
        ->and(httpChapterState($ids['mcp']))->toBe(httpChapterState($ids['rest']))
        ->and(httpChapterState($ids['mcp'])['tags'])->toBe([]);
});

it('refuses a JSON object in place of the tag list before any BookStack call, and keeps the tags of the chapter', function (): void {
    $fixtures = Fixtures::get();
    $writer = $fixtures->userId('writer');
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $id = Json::int($fixtures->nativeAs('writer', 'POST', 'chapters', [
        'book_id' => $fixtures->bookId(),
        'name' => 'Tagged chapter ' . $suffix,
        'tags' => [['name' => 'Kind', 'value' => 'Test'], ['name' => 'Flag']],
    ])->json(), 'id');
    $before = httpChapterState($id);
    $refusedName = 'Refused tag object ' . $suffix;
    expectChapterTagObjectRefusals($fixtures, $token, $id, $refusedName);

    expect(httpChapterState($id))->toBe($before)
        ->and($before['tags'])->toBe([['Kind', 'Test'], ['Flag', '']])
        ->and(httpEntityAudit('chapter', $id))->toBe([['chapter_create', $writer]])
        ->and(httpChaptersNamed($refusedName))->toBe(0);

    expectChapterTagUpdates($token, $id, $suffix);
});

function expectChapterReadParity(Fixtures $fixtures, string $account, string $token, int $chapter, int $hidden): void
{
    $native = $fixtures->nativeReadAs($account, 'chapters/' . $chapter);
    $mcp = httpChapterResult(Mcp::callTool($token, 'bookstack_chapters_read', ['id' => $chapter]));

    expect($native->status)->toBe(200)
        ->and(Json::get($mcp, 'isError'))->toBeFalse()
        ->and(Json::get($mcp, 'structuredContent'))->toBe($native->json())
        ->and(Json::get($native->json(), 'book_id'))->toBe($fixtures->secondBookId());

    foreach (['hidden chapter' => $hidden, 'missing chapter' => 99999999] as $case => $id) {
        $native = $fixtures->nativeReadAs($account, 'chapters/' . $id);
        $mcp = Mcp::callTool($token, 'bookstack_chapters_read', ['id' => $id]);
        $result = httpChapterResult($mcp);

        expect($native->status)->toBe(404, $case)
            ->and(Json::get($result, 'isError'))->toBeTrue()
            ->and(Json::get($result, 'structuredContent'))->toBeNull()
            ->and(Json::string($result, 'content.0.text'))->toBe('BookStack returned HTTP 404: ' . Json::string($native->json(), 'error.message'))
            ->and($mcp->body)->not->toContain('HTTP Checks Hidden Chapter');
    }
}

/** @param array<string, array<string, mixed>> $lists */
function expectChapterListParity(Fixtures $fixtures, string $account, string $token, int $chapter, int $hidden, array $lists): void
{
    $ids = [];

    foreach ($lists as $case => $arguments) {
        $native = $fixtures->nativeReadAs($account, 'chapters' . ($arguments === [] ? '' : '?' . http_build_query($arguments)));
        $mcp = httpChapterResult(Mcp::callTool($token, 'bookstack_chapters_list', $arguments));

        expect($native->status)->toBe(200, $case)
            ->and(Json::get($mcp, 'isError'))->toBeFalse()
            ->and(Json::get($mcp, 'structuredContent'))->toBe($native->json());

        $ids[$case] = array_map(static fn (mixed $item): mixed => Json::get((array) $item, 'id'), array_values(Json::array($native->json(), 'data')));
    }

    expect($ids['the default list'])->toContain($chapter)
        ->and($ids['the default list'])->not->toContain($hidden)
        ->and($ids['a filtered and sorted list'])->toContain($chapter)
        ->and($ids['a list without a result'])->toBe([])
        ->and(Json::get($fixtures->nativeReadAs($account, 'chapters?' . http_build_query($lists['a list without a result']))->json(), 'total'))->toBe(0);
}

/**
 * @param array<string, array{book_id: int, description_html?: string, description?: string, tags?: list<array{name: string, value?: string}>}> $inputs
 * @return array<string, array{mcp: int, rest: int}>
 */
function createChapterTwins(Fixtures $fixtures, string $token, string $suffix, int $writer, array $inputs): array
{
    $chapters = [];

    foreach ($inputs as $case => $input) {
        $mcpName = sprintf('MCP %s chapter %s', $case, $suffix);
        $mcp = httpChapterResult(Mcp::callTool($token, 'bookstack_chapters_create', $input + ['name' => $mcpName]));
        $rest = $fixtures->nativeAs('writer', 'POST', 'chapters', $input + ['name' => sprintf('REST %s chapter %s', $case, $suffix)]);
        $mcpId = Json::int($mcp, 'structuredContent.id');
        $restId = Json::int($rest->json(), 'id');
        $state = httpChapterState($mcpId);

        expect(Json::get($mcp, 'isError'))->toBeFalse($case)
            ->and($rest->status)->toBe(200)
            ->and(array_keys(Json::array($mcp, 'structuredContent')))->toBe(array_keys($rest->json()))
            ->and(Json::get($mcp, 'structuredContent.name'))->toBe($mcpName)
            ->and(Json::get($mcp, 'structuredContent.tags'))->toHaveCount(count($input['tags'] ?? []))
            ->and(httpChapterName($mcpId))->toBe($mcpName)
            ->and($state)->toBe(httpChapterState($restId))
            ->and($state['book_id'])->toBe($input['book_id'])
            ->and([$state['created_by'], $state['updated_by'], $state['owned_by']])->toBe([$writer, $writer, $writer])
            ->and(httpEntityAudit('chapter', $mcpId))->toBe([['chapter_create', $writer]])
            ->and(httpEntityAudit('chapter', $restId))->toBe([['chapter_create', $writer]]);

        $chapters[$case] = ['mcp' => $mcpId, 'rest' => $restId];
    }

    return $chapters;
}

/** @return array<string, array{book_id: int, description_html?: string, description?: string, tags?: list<array{name: string, value?: string}>}> */
function chapterCreationInputs(Fixtures $fixtures): array
{
    return [
        'html' => [
            'book_id' => $fixtures->bookId(),
            'description_html' => '<p>Chapter <strong>description</strong> from HTML.</p>',
            'tags' => [['name' => 'Kind', 'value' => 'Test'], ['name' => 'Flag']],
        ],
        'plain' => [
            'book_id' => $fixtures->secondBookId(),
            'description' => 'Chapter description from plain text.',
        ],
    ];
}

function expectChapterDescriptions(int $htmlId, int $plainId): void
{
    $html = httpChapterState($htmlId);
    $plain = httpChapterState($plainId);

    expect($html['tags'])->toBe([['Kind', 'Test'], ['Flag', '']])
        ->and($html['description_html'])->toContain('<strong>description</strong>')
        ->and($html['description'])->toBe('Chapter description from HTML.')
        ->and($plain['tags'])->toBe([])
        ->and($plain['description'])->toBe('Chapter description from plain text.')
        ->and($plain['description_html'])->toContain('Chapter description from plain text.');
}

/** @param array<string, array{mcp: int, rest: int}> $chapters */
function updateChapterTwins(Fixtures $fixtures, string $token, string $suffix, int $writer, array $chapters): void
{
    // The tags of an update replace all tags. Without tags, an update keeps them.
    $updates = [
        'fields and tags' => [
            'description' => ' Updated description. ',
            'tags' => [['name' => 'Kind', 'value' => 'Changed'], ['name' => 'Added', 'value' => 'Yes']],
        ],
        'name only' => [],
    ];

    foreach ($chapters as $case => ['mcp' => $mcpId, 'rest' => $restId]) {
        $before = httpChapterState($mcpId);

        sendChapterUpdates($fixtures, $token, $case, $suffix, $mcpId, $restId, $updates);

        $after = httpChapterState($mcpId);

        expect($after['book_id'])->toBe($before['book_id'])
            ->and($after['tags'])->toBe([['Kind', 'Changed'], ['Added', 'Yes']])
            // The global middleware of BookStack trims the input strings of REST.
            ->and($after['description'])->toBe('Updated description.')
            ->and($after['updated_by'])->toBe($writer)
            ->and(httpEntityAudit('chapter', $mcpId))->toBe([['chapter_create', $writer], ['chapter_update', $writer], ['chapter_update', $writer]])
            ->and(httpEntityAudit('chapter', $restId))->toBe(httpEntityAudit('chapter', $mcpId));
    }
}

/** @param array<string, array<string, mixed>> $updates */
function sendChapterUpdates(Fixtures $fixtures, string $token, string $case, string $suffix, int $mcpId, int $restId, array $updates): void
{
    foreach ($updates as $update => $change) {
        $mcpName = sprintf('MCP %s %s updated %s', $case, $update, $suffix);
        $mcp = httpChapterResult(Mcp::callTool($token, 'bookstack_chapters_update', ['id' => $mcpId, 'name' => $mcpName] + $change));
        $rest = $fixtures->nativeAs('writer', 'PUT', 'chapters/' . $restId, ['name' => sprintf('REST %s %s updated %s', $case, $update, $suffix)] + $change);

        expect(Json::get($mcp, 'isError'))->toBeFalse($case . ' ' . $update)
            ->and($rest->status)->toBe(200)
            ->and(Json::get($mcp, 'structuredContent.id'))->toBe($mcpId)
            ->and(array_keys(Json::array($mcp, 'structuredContent')))->toBe(array_keys($rest->json()))
            ->and(httpChapterName($mcpId))->toBe($mcpName)
            ->and(httpChapterState($mcpId))->toBe(httpChapterState($restId));
    }
}

/** @return array<string, list<int>> */
function seedPagesForChapterDeletion(Fixtures $fixtures, int $mcpId, int $restId, string $case, string $suffix): array
{
    $pages = [];

    foreach (['mcp' => $mcpId, 'rest' => $restId] as $twin => $chapter) {
        foreach ([1, 2] as $number) {
            $pages[$twin][] = Json::int($fixtures->nativeAs('writer', 'POST', 'pages', [
                'chapter_id' => $chapter,
                'name' => sprintf('Page %d of the %s %s chapter %s', $number, $twin, $case, $suffix),
                'html' => '<p>Page under a chapter.</p>',
            ])->json(), 'id');
        }
    }

    return $pages;
}

/** @param array<string, list<int>> $pages */
function expectChapterDeletion(Fixtures $fixtures, string $case, string $token, int $writer, mixed $book, int $mcpId, int $restId, array $pages): void
{
    expect(httpChapterState($mcpId)['pages'])->toBe(2)
        ->and(httpChapterPageRows($mcpId))->toBe([[$book, $mcpId, false], [$book, $mcpId, false]]);
    $mcp = httpChapterResult(Mcp::callTool($token, 'bookstack_chapters_delete', ['id' => $mcpId]));
    $rest = $fixtures->nativeAs('writer', 'DELETE', 'chapters/' . $restId);
    $bin = httpEntityRecycleBin('chapter', $mcpId);

    expect(Json::get($mcp, 'isError'))->toBeFalse($case)
        ->and(Json::get($mcp, 'structuredContent'))->toBeNull()
        ->and(Json::string($mcp, 'content.0.text'))->toBe('Done.')
        ->and([$rest->status, $rest->body])->toBe([204, ''])
        ->and($fixtures->nativeReadAs('writer', 'chapters/' . $mcpId)->status)->toBe(404)
        ->and($fixtures->nativeReadAs('writer', 'chapters/' . $restId)->status)->toBe(404)
        // One deletion holds the chapter and its pages.
        ->and($bin)->toBe([['deleted_by' => $writer, 'book_id' => $book, 'pages_count' => 2, 'parent' => ['book', $book]]])
        ->and($bin)->toBe(httpEntityRecycleBin('chapter', $restId))
        ->and(httpChapterPageRows($mcpId))->toBe([[$book, $mcpId, true], [$book, $mcpId, true]])
        ->and(httpChapterPageRows($restId))->toBe([[$book, $restId, true], [$book, $restId, true]])
        ->and(httpEntityAudit('chapter', $mcpId))->toBe([['chapter_create', $writer], ['chapter_update', $writer], ['chapter_update', $writer], ['chapter_delete', $writer]])
        ->and(httpEntityAudit('chapter', $restId))->toBe(httpEntityAudit('chapter', $mcpId));

    foreach ($pages as $twin => $ids) {
        foreach ($ids as $page) {
            expect($fixtures->nativeReadAs('writer', 'pages/' . $page)->status)->toBe(404, $twin)
                ->and(httpEntityRecycleBin('page', $page))->toBe([])
                ->and(httpEntityAudit('page', $page))->toBe([['page_create', $writer]]);
        }
    }
}

function expectReadConsentChapterRefusals(Fixtures $fixtures, string $token, int $target, string $refusedName, string $suffix): void
{
    foreach ([
        ['bookstack_chapters_create', ['book_id' => $fixtures->bookId(), 'name' => $refusedName]],
        ['bookstack_chapters_update', ['id' => $target, 'name' => $refusedName]],
        ['bookstack_chapters_update', ['id' => $target, 'book_id' => $fixtures->secondBookId()]],
        ['bookstack_chapters_delete', ['id' => $target]],
    ] as [$tool, $arguments]) {
        $response = Mcp::callTool($token, $tool, $arguments);

        expect($response->status)->toBe(403)
            ->and($response->header('WWW-Authenticate'))->toContain('error="insufficient_scope"')->toContain('scope="mcp:read mcp:write"')
            ->and($response->body)->not->toContain($suffix);
    }
}

function expectChapterPermissionRefusals(Fixtures $fixtures, string $token, int $target, int $hidden, string $refusedName): void
{
    $cases = [
        'create in a visible book' => ['bookstack_chapters_create', 'POST', 'chapters', ['book_id' => $fixtures->bookId(), 'name' => $refusedName], 403],
        'create in a hidden book' => ['bookstack_chapters_create', 'POST', 'chapters', ['book_id' => $fixtures->hiddenParentId('book'), 'name' => $refusedName], 404],
        'update a visible chapter' => ['bookstack_chapters_update', 'PUT', 'chapters/' . $target, ['id' => $target, 'name' => $refusedName, 'tags' => []], 403],
        'move a visible chapter' => ['bookstack_chapters_update', 'PUT', 'chapters/' . $target, ['id' => $target, 'book_id' => $fixtures->secondBookId()], 403],
        'delete a visible chapter' => ['bookstack_chapters_delete', 'DELETE', 'chapters/' . $target, ['id' => $target], 403],
        'update a hidden chapter' => ['bookstack_chapters_update', 'PUT', 'chapters/' . $hidden, ['id' => $hidden, 'name' => $refusedName], 404],
        'delete a hidden chapter' => ['bookstack_chapters_delete', 'DELETE', 'chapters/' . $hidden, ['id' => $hidden], 404],
    ];

    foreach ($cases as $case => [$tool, $method, $path, $arguments, $status]) {
        $mcp = Mcp::callTool($token, $tool, $arguments);
        $rest = $fixtures->nativeAs('reader', $method, $path, array_diff_key($arguments, ['id' => true]));
        $result = httpChapterResult($mcp);

        expect($rest->status)->toBe($status, $case)
            ->and(Json::get($result, 'isError'))->toBeTrue()
            ->and(Json::get($result, 'structuredContent'))->toBeNull()
            ->and(Json::string($result, 'content.0.text'))
            ->toBe(sprintf('BookStack returned HTTP %d: %s', $status, Json::string($rest->json(), 'error.message')))
            ->and($mcp->body)->not->toContain('HTTP Checks Hidden')
            ->and($mcp->body)->not->toContain('Kept description');
    }
}

function expectInvalidChapterRefusals(Fixtures $fixtures, string $token, int $target, string $refusedName): void
{
    $create = ['book_id' => $fixtures->bookId(), 'name' => $refusedName];
    $cases = [
        'a name over 255 characters' => ['bookstack_chapters_create', 'POST', 'chapters', ['book_id' => $fixtures->bookId(), 'name' => $refusedName . str_repeat('x', 256)], 422],
        'a description over 1900 characters' => ['bookstack_chapters_create', 'POST', 'chapters', $create + ['description' => str_repeat('x', 1901)], 422],
        'an HTML description over 2000 characters' => ['bookstack_chapters_create', 'POST', 'chapters', $create + ['description_html' => '<p>' . str_repeat('x', 2000) . '</p>'], 422],
        'a missing book' => ['bookstack_chapters_create', 'POST', 'chapters', ['book_id' => 99999999] + $create, 404],
        'a hidden book' => ['bookstack_chapters_create', 'POST', 'chapters', ['book_id' => $fixtures->hiddenParentId('book')] + $create, 404],
        'a new name over 255 characters' => ['bookstack_chapters_update', 'PUT', 'chapters/' . $target, ['id' => $target, 'name' => str_repeat('x', 256)], 422],
        'a new HTML description over 2000 characters' => ['bookstack_chapters_update', 'PUT', 'chapters/' . $target, ['id' => $target, 'description_html' => str_repeat('x', 2001)], 422],
        'an update of a missing chapter' => ['bookstack_chapters_update', 'PUT', 'chapters/99999999', ['id' => 99999999, 'name' => $refusedName], 404],
        'a deletion of a missing chapter' => ['bookstack_chapters_delete', 'DELETE', 'chapters/99999999', ['id' => 99999999], 404],
    ];

    foreach ($cases as $case => [$tool, $method, $path, $arguments, $status]) {
        $mcp = Mcp::callTool($token, $tool, $arguments);
        $rest = $fixtures->nativeAs('writer', $method, $path, array_diff_key($arguments, ['id' => true]));
        $result = httpChapterResult($mcp);

        expect($rest->status)->toBe($status, $case)
            ->and(Json::get($result, 'isError'))->toBeTrue()
            ->and(Json::get($result, 'structuredContent'))->toBeNull()
            ->and(Json::string($result, 'content.0.text'))
            ->toBe(sprintf('BookStack returned HTTP %d: %s', $status, Json::string($rest->json(), 'error.message')))
            ->and($mcp->body)->not->toContain('HTTP Checks Hidden');
    }
}

function expectChapterTagObjectRefusals(Fixtures $fixtures, string $token, int $id, string $refusedName): void
{
    // JSON encodes an object as {}, or as {"0": ...} when its keys are 0, 1, 2...
    // PHP decodes these two objects to the same arrays as [] and [...].
    $objects = [
        'an empty object' => (object) [],
        'an object with list keys' => (object) [['name' => 'Replaced']],
        'an object with tag keys' => (object) ['name' => 'Replaced'],
    ];

    foreach ($objects as $case => $object) {
        $calls = [
            'update' => ['bookstack_chapters_update', ['id' => $id, 'tags' => $object]],
            'create' => ['bookstack_chapters_create', ['book_id' => $fixtures->bookId(), 'name' => $refusedName, 'tags' => $object]],
        ];

        foreach ($calls as $call => [$tool, $arguments]) {
            $response = Mcp::callTool($token, $tool, $arguments);
            $result = httpChapterResult($response);

            expect(Json::get($result, 'isError'))->toBeTrue(sprintf('%s, %s', $call, $case))
                ->and(Json::string($result, 'content.0.text'))->toContain('The "tags" argument must be of type array')
                ->and($response->body)->not->toContain('BookStack returned');
        }
    }
}

function expectChapterTagUpdates(string $token, int $id, string $suffix): void
{
    // Without tags, an update keeps them. A list replaces them. An empty list removes them.
    $updates = [
        'no tags' => [[], [['Kind', 'Test'], ['Flag', '']]],
        'a valid list' => [['tags' => [['name' => 'Kind', 'value' => 'Changed']]], [['Kind', 'Changed']]],
        'an empty list' => [['tags' => []], []],
    ];

    foreach ($updates as $case => [$change, $tags]) {
        $name = sprintf('Tagged chapter, %s, %s', $case, $suffix);
        $result = httpChapterResult(Mcp::callTool($token, 'bookstack_chapters_update', ['id' => $id, 'name' => $name] + $change));

        expect(Json::get($result, 'isError'))->toBeFalse($case)
            ->and(httpChapterName($id))->toBe($name)
            ->and(httpChapterState($id)['tags'])->toBe($tags, $case);
    }
}
