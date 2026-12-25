<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/*
 * The moves of pages and chapters: the update tools take a new parent, as the
 * native PUT routes do. Each MCP move has a twin REST move, with the native
 * token of the same account. The checks compare the hierarchy, the pages of a
 * moved chapter, the links of other pages to the moved content, the audit log
 * and the refusals of BookStack.
 */

/**
 * @return array<array-key, mixed>
 */
function httpMoveResult(HttpResponse $response): array
{
    expect($response->status)->toBe(200);

    return Json::array($response->json(), 'result');
}

/**
 * Two new books and a chapter in each, created by the admin.
 *
 * @return array{source: int, destination: int, source_chapter: int, destination_chapter: int}
 */
function httpMoveContent(string $suffix): array
{
    $fixtures = Fixtures::get();
    $create = static function (string $path, array $input) use ($fixtures): int {
        $response = $fixtures->nativeApi('POST', $path, $input);
        expect($response->status)->toBe(200);

        return Json::int($response->json(), 'id');
    };
    $source = $create('books', ['name' => 'Move source ' . $suffix]);
    $destination = $create('books', ['name' => 'Move destination ' . $suffix]);

    return [
        'source' => $source,
        'destination' => $destination,
        'source_chapter' => $create('chapters', ['book_id' => $source, 'name' => 'Move source chapter ' . $suffix]),
        'destination_chapter' => $create('chapters', ['book_id' => $destination, 'name' => 'Move destination chapter ' . $suffix]),
    ];
}

/**
 * The web URL of a page or a chapter, from its current slugs.
 */
function httpMoveUrl(string $type, int $id): string
{
    $fixtures = Fixtures::get();
    $entity = $fixtures->nativeApi('GET', $type . 's/' . $id)->json();
    $book = $fixtures->nativeApi('GET', 'books/' . Json::int($entity, 'book_id'))->json();

    return sprintf('%s/books/%s/%s/%s', $fixtures->baseUrl(), Json::string($book, 'slug'), $type, Json::string($entity, 'slug'));
}

/**
 * The fields of a page that a move sets, read through REST as the admin.
 * The name is not in the list: the MCP page and its REST twin have distinct names.
 *
 * @return array<string, mixed>
 */
function httpMovedPage(int $id): array
{
    $response = Fixtures::get()->nativeApi('GET', 'pages/' . $id);
    expect($response->status)->toBe(200);
    $page = $response->json();

    return [
        'book_id' => Json::get($page, 'book_id'),
        'chapter_id' => Json::get($page, 'chapter_id'),
        'draft' => Json::get($page, 'draft'),
        'revision_count' => Json::get($page, 'revision_count'),
        'updated_by' => Json::get($page, 'updated_by.id'),
        'owned_by' => Json::get($page, 'owned_by.id'),
    ];
}

/**
 * The stored HTML of a page.
 */
function httpMoveRawHtml(int $id): string
{
    return Json::string(Fixtures::get()->nativeApi('GET', 'pages/' . $id)->json(), 'raw_html');
}

/**
 * @return list<array{mixed, mixed}>
 */
function httpMoveAudit(string $type, int $id): array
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
 * Every chapter and page row of the books, read in the database of the test
 * instance and ordered by ID. The read includes the drafts and the deleted
 * pages, which the REST lists of BookStack do not show.
 *
 * @param list<int> $books
 *
 * @return list<array<string, mixed>>
 */
function httpMoveRows(array $books): array
{
    $rows = [];

    foreach ($books as $book) {
        $rows = [...$rows, ...Database::rows('entities', ['book_id' => $book])];
    }

    usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

    return $rows;
}

/**
 * The text of a refusal as the MCP result gives it, from the REST twin.
 */
function httpMoveRefusal(HttpResponse $rest): string
{
    $body = $rest->json();
    $message = Json::get($body, 'error.message') ?? Json::get($body, 'message');

    return sprintf('BookStack returned HTTP %d: %s', $rest->status, is_string($message) ? $message : '');
}

/**
 * Creates a page as the writer, through REST.
 *
 * @param array<string, mixed> $input
 */
function httpMoveNewPage(array $input): int
{
    $response = Fixtures::get()->nativeAs('writer', 'POST', 'pages', $input);
    expect($response->status)->toBe(200);

    return Json::int($response->json(), 'id');
}

it('moves a page between a book, a chapter of another book and back, and updates the links to it, as REST does', function (): void {
    $fixtures = Fixtures::get();
    $writer = $fixtures->userId('writer');
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $content = httpMoveContent($suffix);
    $pages = createMovePageTwins($content['source'], $suffix);

    // The chapter of a page at the root of its book.
    $root = httpMovedPage($pages['mcp']['page'])['chapter_id'];
    // The arguments, the new parent, and if the page moves and its URL changes.
    // The URL of a page has its book and not its chapter.
    $moves = pageMoveCases($content, $root);
    $audit = [['page_create', $writer]];

    foreach ($moves as $case => [$arguments, $parent, $moved, $newUrl]) {
        $urls = ['mcp' => httpMoveUrl('page', $pages['mcp']['page']), 'rest' => httpMoveUrl('page', $pages['rest']['page'])];
        $named = static fn (string $twin): array => isset($arguments['name'])
            ? ['name' => sprintf('%s %s page %s', $twin, $arguments['name'], $suffix)] + $arguments
            : $arguments;
        $mcp = httpMoveResult(Mcp::callTool($token, 'bookstack_pages_update', ['id' => $pages['mcp']['page']] + $named('mcp')));
        $rest = $fixtures->nativeAs('writer', 'PUT', 'pages/' . $pages['rest']['page'], $named('rest'));
        $audit = [...$audit, ...($moved ? [['page_move', $writer]] : []), ['page_update', $writer]];
        expectPageMoveState($mcp, $rest, $pages, $parent, $audit, $case);

        expectMovedPageLinks($fixtures, $pages, $urls, $newUrl, $content['destination_chapter'], $parent[1], $case);
    }
});

it('moves a chapter with its pages to another book and back, and updates the links to them, as REST does', function (): void {
    $fixtures = Fixtures::get();
    $writer = $fixtures->userId('writer');
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $content = httpMoveContent($suffix);
    $twins = createMoveChapterTwins($fixtures, $content['source'], $suffix);

    $moves = chapterMoveCases($content['source'], $content['destination']);
    $audit = [['chapter_create', $writer]];

    foreach ($moves as $case => [$arguments, $book, $moved]) {
        $named = static fn (string $twin): array => isset($arguments['name'])
            ? ['name' => sprintf('%s %s chapter %s', $twin, $arguments['name'], $suffix)] + $arguments
            : $arguments;
        $mcp = httpMoveResult(Mcp::callTool($token, 'bookstack_chapters_update', ['id' => $twins['mcp']['chapter']] + $named('mcp')));
        $rest = $fixtures->nativeAs('writer', 'PUT', 'chapters/' . $twins['rest']['chapter'], $named('rest'));
        $audit = [...$audit, ...($moved ? [['chapter_move', $writer]] : []), ['chapter_update', $writer]];

        expect(Json::get($mcp, 'isError'))->toBeFalse($case)
            ->and($rest->status)->toBe(200, $case)
            ->and(Json::get($mcp, 'structuredContent.book_id'))->toBe($book, $case)
            ->and(array_keys(Json::array($mcp, 'structuredContent')))->toBe(array_keys($rest->json()))
            ->and(Json::get($mcp, 'structuredContent.tags'))->toBe(Json::get($rest->json(), 'tags'))
            ->and(httpMoveAudit('chapter', $twins['mcp']['chapter']))->toBe($audit, $case)
            ->and(httpMoveAudit('chapter', $twins['rest']['chapter']))->toBe($audit, $case);

        expectMovedChapterChildren($fixtures, $twins, $writer, $book, $case);
    }
});

it('refuses a move when the account may change only the source, and the reverse, as REST does, without a change', function (): void {
    $fixtures = Fixtures::get();
    $suffix = bin2hex(random_bytes(4));
    $content = httpMoveContent($suffix);
    $page = Json::int($fixtures->nativeApi('POST', 'pages', ['book_id' => $content['source'], 'name' => 'Refused move page ' . $suffix, 'html' => '<p>Kept.</p>'])->json(), 'id');
    $child = Json::int($fixtures->nativeApi('POST', 'pages', ['chapter_id' => $content['source_chapter'], 'name' => 'Refused move child ' . $suffix, 'html' => '<p>Kept.</p>'])->json(), 'id');
    restrictMoveBookPermissions($fixtures, $content);
    $refusedName = 'Refused move ' . $suffix;
    $cases = [
        'a page to the other book' => ['bookstack_pages_update', 'pages/' . $page, ['id' => $page, 'book_id' => $content['destination'], 'name' => $refusedName]],
        'a page to a chapter of the other book' => ['bookstack_pages_update', 'pages/' . $page, ['id' => $page, 'chapter_id' => $content['destination_chapter'], 'name' => $refusedName]],
        'a page of a chapter to the other book' => ['bookstack_pages_update', 'pages/' . $child, ['id' => $child, 'book_id' => $content['destination']]],
        'a chapter to the other book' => ['bookstack_chapters_update', 'chapters/' . $content['source_chapter'], ['id' => $content['source_chapter'], 'book_id' => $content['destination'], 'name' => $refusedName]],
    ];
    $books = [$content['source'], $content['destination']];
    $rows = httpMoveRows($books);
    $audit = [
        'page' => httpMoveAudit('page', $page),
        'child' => httpMoveAudit('page', $child),
        'chapter' => httpMoveAudit('chapter', $content['source_chapter']),
    ];
    expectMovePermissionRefusals($fixtures, $cases, $books, $rows);

    expect(httpMoveAudit('page', $page))->toBe($audit['page'])
        ->and(httpMoveAudit('page', $child))->toBe($audit['child'])
        ->and(httpMoveAudit('chapter', $content['source_chapter']))->toBe($audit['chapter'])
        ->and(Json::int($fixtures->nativeApi('GET', 'pages?' . http_build_query(['filter' => ['name' => $refusedName]]))->json(), 'total'))->toBe(0)
        ->and(Json::int($fixtures->nativeApi('GET', 'chapters?' . http_build_query(['filter' => ['name' => $refusedName]]))->json(), 'total'))->toBe(0);
    expectRightsOnAllowedBook($page, $content, $suffix);
});

it('refuses a move to a missing or hidden parent as REST does, without a change or a disclosure', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $content = httpMoveContent($suffix);
    $page = httpMoveNewPage(['book_id' => $content['source'], 'name' => 'Missing parent page ' . $suffix, 'html' => '<p>Kept.</p>']);
    $chapter = $content['source_chapter'];
    $hiddenBook = $fixtures->hiddenParentId('book');
    $hiddenChapter = $fixtures->hiddenParentId('chapter');
    $refusedName = 'Refused parent ' . $suffix;
    $cases = invalidMoveCases($page, $chapter, $hiddenBook, $hiddenChapter, $content['destination'], $refusedName);
    $books = [$content['source'], $content['destination'], $hiddenBook, $fixtures->bookId()];
    $rows = httpMoveRows($books);
    $audit = [httpMoveAudit('page', $page), httpMoveAudit('chapter', $chapter)];

    expectMissingMoveParentRefusals($fixtures, $token, $cases, $books, $rows);

    expect([httpMoveAudit('page', $page), httpMoveAudit('chapter', $chapter)])->toBe($audit)
        ->and(Json::int($fixtures->nativeApi('GET', 'pages?' . http_build_query(['filter' => ['name' => $refusedName]]))->json(), 'total'))->toBe(0)
        ->and(Json::int($fixtures->nativeApi('GET', 'chapters?' . http_build_query(['filter' => ['name' => $refusedName]]))->json(), 'total'))->toBe(0);
});

/** @return array<string, array{page: int, link: int}> */
function createMovePageTwins(int $bookId, string $suffix): array
{
    $pages = [];

    foreach (['mcp', 'rest'] as $twin) {
        $page = httpMoveNewPage(['book_id' => $bookId, 'name' => sprintf('%s moved page %s', $twin, $suffix), 'html' => '<p>Moved page.</p>']);
        $link = httpMoveNewPage([
            'book_id' => $bookId,
            'name' => sprintf('%s link page %s', $twin, $suffix),
            'html' => '<p><a href="' . httpMoveUrl('page', $page) . '">Link to the moved page</a></p>',
        ]);
        $pages[$twin] = ['page' => $page, 'link' => $link];
    }

    return $pages;
}

/**
 * @param array<string, array{page: int, link: int}> $pages
 * @param array<string, string> $urls
 */
function expectMovedPageLinks(Fixtures $fixtures, array $pages, array $urls, bool $newUrl, int $destination, mixed $chapter, string $case): void
{
    foreach (['mcp', 'rest'] as $twin) {
        $url = httpMoveUrl('page', $pages[$twin]['page']);
        $html = httpMoveRawHtml($pages[$twin]['link']);

        // BookStack changes the links of the other pages to the new URL.
        expect($url !== $urls[$twin])->toBe($newUrl, $case . ' ' . $twin)
            ->and($html)->toContain('href="' . $url . '"');
    }

    $chapterPages = array_map(
        static fn (mixed $page): mixed => Json::get((array) $page, 'id'),
        array_values(Json::array($fixtures->nativeApi('GET', 'chapters/' . $destination)->json(), 'pages')),
    );

    expect(in_array($pages['mcp']['page'], $chapterPages, true))->toBe($chapter === $destination, $case)
        ->and(in_array($pages['rest']['page'], $chapterPages, true))->toBe($chapter === $destination, $case);
}

/** @return array<string, array{chapter: int, children: list<int>, link: int}> */
function createMoveChapterTwins(Fixtures $fixtures, int $bookId, string $suffix): array
{
    $twins = [];

    foreach (['mcp', 'rest'] as $twin) {
        $chapter = Json::int($fixtures->nativeAs('writer', 'POST', 'chapters', [
            'book_id' => $bookId,
            'name' => sprintf('%s moved chapter %s', $twin, $suffix),
        ])->json(), 'id');
        $children = [];

        foreach ([1, 2] as $number) {
            $children[] = httpMoveNewPage(['chapter_id' => $chapter, 'name' => sprintf('%s child %d %s', $twin, $number, $suffix), 'html' => '<p>Child page.</p>']);
        }

        $link = httpMoveNewPage([
            'book_id' => $bookId,
            'name' => sprintf('%s chapter link page %s', $twin, $suffix),
            'html' => sprintf(
                '<p><a href="%s">Chapter</a> and <a href="%s">child page</a></p>',
                httpMoveUrl('chapter', $chapter),
                httpMoveUrl('page', $children[0]),
            ),
        ]);
        $twins[$twin] = ['chapter' => $chapter, 'children' => $children, 'link' => $link];
    }

    return $twins;
}

/** @param array<string, array{chapter: int, children: list<int>, link: int}> $twins */
function expectMovedChapterChildren(Fixtures $fixtures, array $twins, int $writer, int $book, string $case): void
{
    foreach ($twins as ['chapter' => $chapter, 'children' => $children, 'link' => $link]) {
        $rows = array_map(
            static fn (array $row): array => [$row['id'], $row['book_id'], $row['chapter_id']],
            Database::rows('entities', ['type' => 'page', 'chapter_id' => $chapter]),
        );
        $html = httpMoveRawHtml($link);

        // The pages of the chapter follow it, and the links follow them.
        expect(Json::get($fixtures->nativeApi('GET', 'chapters/' . $chapter)->json(), 'book_id'))->toBe($book, $case)
            ->and($rows)->toEqualCanonicalizing([[$children[0], $book, $chapter], [$children[1], $book, $chapter]])
            ->and(httpMovedPage($children[0])['book_id'])->toBe($book)
            ->and(httpMoveAudit('page', $children[0]))->toBe([['page_create', $writer]])
            ->and($html)->toContain('href="' . httpMoveUrl('chapter', $chapter) . '"')
            ->and($html)->toContain('href="' . httpMoveUrl('page', $children[0]) . '"');
    }

    // Each child page keeps the ID of its own chapter.
    $child = static fn (int $page): array => array_diff_key(httpMovedPage($page), ['chapter_id' => true]);

    expect($child($twins['mcp']['children'][1]))->toBe($child($twins['rest']['children'][1]))
        ->and(httpMovedPage($twins['mcp']['link']))->toBe(httpMovedPage($twins['rest']['link']));
}

/** @return array<string, array{array{book_id: int, name?: string, tags?: list<array{name: string, value: string}>}, int, bool}> */
function chapterMoveCases(int $source, int $destination): array
{
    return [
        'to another book with a new name' => [['book_id' => $destination, 'name' => 'renamed'], $destination, true],
        'to the same book' => [['book_id' => $destination], $destination, false],
        'back to the first book with tags' => [['book_id' => $source, 'tags' => [['name' => 'Moved', 'value' => 'Back']]], $source, true],
    ];
}

/**
 * @param array{source: int, destination: int, destination_chapter: int} $content
 * @return array<string, array{array{book_id?: int, chapter_id?: int, name?: string}, array{int, mixed}, bool, bool}>
 */
function pageMoveCases(array $content, mixed $root): array
{
    return [
        'to a chapter of another book' => [['chapter_id' => $content['destination_chapter']], [$content['destination'], $content['destination_chapter']], true, true],
        'to the root of this book' => [['book_id' => $content['destination']], [$content['destination'], $root], true, false],
        'to the same parent' => [['book_id' => $content['destination']], [$content['destination'], $root], false, false],
        'back to the first book with a new name' => [['book_id' => $content['source'], 'name' => 'renamed'], [$content['source'], $root], true, true],
        // The chapter wins over the book, as in BookStack.
        'to a chapter, also with a book' => [['book_id' => $content['source'], 'chapter_id' => $content['destination_chapter']], [$content['destination'], $content['destination_chapter']], true, true],
    ];
}

/**
 * @param array<string, array{string, string, array<string, mixed>}> $cases
 * @param list<int> $books
 * @param array<array-key, mixed> $rows
 */
function expectMovePermissionRefusals(Fixtures $fixtures, array $cases, array $books, array $rows): void
{
    foreach (['source', 'destination'] as $account) {
        $token = OAuth::token($account, OAuth::WRITE)->accessToken;

        foreach ($cases as $case => [$tool, $path, $arguments]) {
            $mcp = Mcp::callTool($token, $tool, $arguments);
            $afterMcp = httpMoveRows($books);
            $rest = $fixtures->nativeAs($account, 'PUT', $path, array_diff_key($arguments, ['id' => true]));
            $result = httpMoveResult($mcp);

            expect($rest->status)->toBe(403, $account . ': ' . $case)
                ->and(Json::get($result, 'isError'))->toBeTrue()
                ->and(Json::get($result, 'structuredContent'))->toBeNull()
                ->and(Json::string($result, 'content.0.text'))->toBe(httpMoveRefusal($rest))
                ->and($mcp->body)->not->toContain('Kept.')
                ->and($afterMcp)->toBe($rows, $account . ': ' . $case . ' after the MCP refusal')
                ->and(httpMoveRows($books))->toBe($rows, $account . ': ' . $case . ' after the REST refusal');
        }
    }
}

/** @param array{source: int, destination: int, destination_chapter: int} $content */
function expectRightsOnAllowedBook(int $page, array $content, string $suffix): void
{

    // Each account still has its rights on its own book.
    $source = httpMoveResult(Mcp::callTool(OAuth::token('source', OAuth::WRITE)->accessToken, 'bookstack_pages_update', ['id' => $page, 'name' => 'Renamed in place ' . $suffix]));
    $destination = httpMoveResult(Mcp::callTool(OAuth::token('destination', OAuth::WRITE)->accessToken, 'bookstack_pages_create', [
        'chapter_id' => $content['destination_chapter'],
        'name' => 'Created in the destination ' . $suffix,
        'html' => '<p>Allowed.</p>',
    ]));

    expect(Json::get($source, 'isError'))->toBeFalse()
        ->and(Json::get($source, 'structuredContent.book_id'))->toBe($content['source'])
        ->and(Json::get($destination, 'isError'))->toBeFalse()
        ->and(Json::get($destination, 'structuredContent.book_id'))->toBe($content['destination']);
}

/** @param array{source: int, destination: int} $content */
function restrictMoveBookPermissions(Fixtures $fixtures, array $content): void
{
    $viewOnly = ['view' => true, 'create' => false, 'update' => false, 'delete' => false];

    // Each role keeps all its rights on one book and can only see the other book.
    foreach (['destination' => 'source', 'source' => 'destination'] as $book => $role) {
        $response = $fixtures->nativeApi('PUT', 'content-permissions/book/' . $content[$book], [
            'role_permissions' => [['role_id' => $fixtures->roleId($role)] + $viewOnly],
        ]);
        expect($response->status)->toBe(200);
    }
}

/** @return array<string, array{string, string, array<string, mixed>, int}> */
function invalidMoveCases(int $page, int $chapter, int $hiddenBook, int $hiddenChapter, int $destination, string $refusedName): array
{
    return [
        'a page to a missing book' => ['bookstack_pages_update', 'pages/' . $page, ['id' => $page, 'book_id' => 99999999, 'name' => $refusedName], 404],
        'a page to book 0' => ['bookstack_pages_update', 'pages/' . $page, ['id' => $page, 'book_id' => 0], 404],
        'a page to a missing chapter' => ['bookstack_pages_update', 'pages/' . $page, ['id' => $page, 'chapter_id' => 99999999, 'name' => $refusedName], 404],
        'a page to a hidden book' => ['bookstack_pages_update', 'pages/' . $page, ['id' => $page, 'book_id' => $hiddenBook], 404],
        'a page to a hidden chapter' => ['bookstack_pages_update', 'pages/' . $page, ['id' => $page, 'chapter_id' => $hiddenChapter], 404],
        'a missing page' => ['bookstack_pages_update', 'pages/99999999', ['id' => 99999999, 'book_id' => $destination], 404],
        // BookStack answers a failed chapter move with HTTP 500.
        'a chapter to a missing book' => ['bookstack_chapters_update', 'chapters/' . $chapter, ['id' => $chapter, 'book_id' => 99999999, 'name' => $refusedName], 500],
        'a chapter to book 0' => ['bookstack_chapters_update', 'chapters/' . $chapter, ['id' => $chapter, 'book_id' => 0], 500],
        'a chapter to a hidden book' => ['bookstack_chapters_update', 'chapters/' . $chapter, ['id' => $chapter, 'book_id' => $hiddenBook], 500],
        'a missing chapter' => ['bookstack_chapters_update', 'chapters/99999999', ['id' => 99999999, 'book_id' => $destination], 404],
    ];
}

/**
 * @param array<string, array{string, string, array<string, mixed>, int}> $cases
 * @param list<int> $books
 * @param array<array-key, mixed> $rows
 */
function expectMissingMoveParentRefusals(Fixtures $fixtures, string $token, array $cases, array $books, array $rows): void
{
    foreach ($cases as $case => [$tool, $path, $arguments, $status]) {
        $mcp = Mcp::callTool($token, $tool, $arguments);
        $afterMcp = httpMoveRows($books);
        $rest = $fixtures->nativeAs('writer', 'PUT', $path, array_diff_key($arguments, ['id' => true]));
        $result = httpMoveResult($mcp);

        expect($rest->status)->toBe($status, $case)
            ->and(Json::get($result, 'isError'))->toBeTrue()
            ->and(Json::get($result, 'structuredContent'))->toBeNull()
            ->and(Json::string($result, 'content.0.text'))->toBe(httpMoveRefusal($rest))
            ->and($mcp->body)->not->toContain('HTTP Checks Hidden')
            ->and($afterMcp)->toBe($rows, $case . ' after the MCP refusal')
            ->and(httpMoveRows($books))->toBe($rows, $case . ' after the REST refusal');
    }
}

/**
 * @param array<array-key, mixed> $mcp
 * @param array<string, array{page: int, link: int}> $pages
 * @param array{int, mixed} $parent
 * @param list<array{string, int}> $audit
 */
function expectPageMoveState(array $mcp, HttpResponse $rest, array $pages, array $parent, array $audit, string $case): void
{
    $state = httpMovedPage($pages['mcp']['page']);

    expect(Json::get($mcp, 'isError'))->toBeFalse($case)
        ->and($rest->status)->toBe(200, $case)
        ->and([Json::get($mcp, 'structuredContent.book_id'), Json::get($mcp, 'structuredContent.chapter_id')])->toBe($parent, $case)
        ->and(array_keys(Json::array($mcp, 'structuredContent')))->toBe(array_keys($rest->json()))
        ->and([$state['book_id'], $state['chapter_id']])->toBe($parent, $case)
        ->and($state)->toBe(httpMovedPage($pages['rest']['page']), $case)
        ->and(httpMovedPage($pages['mcp']['link']))->toBe(httpMovedPage($pages['rest']['link']), $case)
        ->and(httpMoveAudit('page', $pages['mcp']['page']))->toBe($audit, $case)
        ->and(httpMoveAudit('page', $pages['rest']['page']))->toBe($audit, $case);
}
