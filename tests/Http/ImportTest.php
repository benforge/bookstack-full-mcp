<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\Multipart;
use BookStackFullMcp\Tests\Http\Support\OAuth;

// The upload limit of the module, and the BookStack limit at FILE_UPLOAD_SIZE_LIMIT=1 of setup.sh.
const HTTP_IMPORT_MODULE_LIMIT = 1048576;
const HTTP_IMPORT_BOOKSTACK_LIMIT = 1024000;

/**
 * A book with one chapter and one page in the chapter, made by the admin,
 * and the portable ZIP exports of the book, the chapter and the page.
 *
 * @return array{book: string, chapter: string, page: string}
 */
function importZips(string $name): array
{
    $fixtures = Fixtures::get();
    $book = Json::int($fixtures->nativeApi('POST', 'books', ['name' => $name])->json(), 'id');
    $chapter = Json::int($fixtures->nativeApi('POST', 'chapters', ['book_id' => $book, 'name' => $name . ' chapter'])->json(), 'id');
    $page = $fixtures->nativeApi('POST', 'pages', ['chapter_id' => $chapter, 'name' => $name . ' page', 'markdown' => 'Imported text of ' . $name]);
    $export = static function (string $path) use ($fixtures): string {
        $export = $fixtures->nativeApi('GET', $path . '/export/zip');
        expect($export->status)->toBe(200, $path);

        return $export->body;
    };

    return ['book' => $export('books/' . $book), 'chapter' => $export('chapters/' . $chapter), 'page' => $export('pages/' . Json::int($page->json(), 'id'))];
}

/** Store padding without compression to increase the ZIP size without increasing data.json. */
function importZipWithData(string $data, int $padding = 0): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'bsfm-import');
    $zip = new ZipArchive();
    expect($zip->open($path, ZipArchive::OVERWRITE))->toBeTrue();
    $zip->addFromString('data.json', $data);
    if ($padding > 0) {
        $zip->addFromString('padding', str_repeat('x', $padding));
        $zip->setCompressionName('padding', ZipArchive::CM_STORE);
    }

    $zip->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

/** @return array{file: array{name: string, content_base64: string}} */
function importFile(string $name, string $bytes): array
{
    return ['file' => ['name' => $name, 'content_base64' => base64_encode($bytes)]];
}

/**
 * @param array<string, mixed> $arguments
 *
 * @return array<array-key, mixed>
 */
function importCall(string $token, string $action, array $arguments): array
{
    return Mcp::result(Mcp::callTool($token, 'bookstack_imports_' . $action, $arguments));
}

/**
 * @param array<array-key, mixed> $result
 *
 * @return array<array-key, mixed>
 */
function importData(array $result): array
{
    expect(Json::get($result, 'isError'))->toBeFalse(Json::encode($result));

    return Json::array($result, 'structuredContent');
}

/** Uploads a file to the native import route, as a REST client does. */
function importUpload(string $account, string $name, string $bytes): HttpResponse
{
    $fixtures = Fixtures::get();

    return Multipart::send($fixtures->baseUrl() . '/api/imports', $fixtures->nativeHeaders($account), [], $name, $bytes);
}

/**
 * The text of a refusal as the MCP result gives it, from the REST twin. The
 * permission middleware of BookStack gives the error as a string.
 */
function importRefusal(HttpResponse $rest): string
{
    $body = $rest->json();
    $message = Json::get($body, 'error.message') ?? Json::get($body, 'error') ?? Json::get($body, 'message');

    return sprintf('BookStack returned HTTP %d: %s', $rest->status, (is_string($message) ? $message : '') . $rest->validationDetails());
}

/** @param array<array-key, mixed> $result */
function expectImportError(array $result, string $text): void
{
    expect(Json::get($result, 'isError'))->toBeTrue(Json::encode($result))
        ->and(Json::get($result, 'structuredContent'))->toBeNull()
        ->and(Json::string($result, 'content.0.text'))->toBe($text);
}

/**
 * The stored imports and the number of books, chapters and pages.
 *
 * @return array{list<array<string, mixed>>, int}
 */
function importState(): array
{
    return [Database::rows('imports'), count(Database::rows('entities'))];
}

/**
 * Uploads a ZIP file by MCP and by REST as the same account. Both give the
 * same import, with other IDs, storage paths and dates.
 *
 * @return array{int, int} the import IDs by MCP, then by REST
 */
function importTwins(string $account, string $token, string $type, string $bytes): array
{
    $mcp = importData(importCall($token, 'create', importFile($type . '.zip', $bytes)));
    $rest = importUpload($account, $type . '.zip', $bytes);
    expect($rest->status)->toBe(200, $rest->body);
    $other = array_flip(['id', 'path', 'created_at', 'updated_at']);

    expect(array_keys($mcp))->toBe(array_keys($rest->json()))
        ->and(array_diff_key($mcp, $other))->toBe(array_diff_key($rest->json(), $other))
        ->and([Json::get($mcp, 'type'), Json::get($mcp, 'size'), Json::get($mcp, 'created_by')])->toBe([$type, strlen($bytes), Fixtures::get()->userId($account)]);

    return [Json::int($mcp, 'id'), Json::int($rest->json(), 'id')];
}

/**
 * Runs an import by MCP and its twin by REST. Both give the same item, with
 * other IDs, slugs, dates and positions: the twin comes after the item in
 * the same parent. Neither import stays pending.
 *
 * @param array{int, int} $ids
 * @param array<string, int|string> $parent
 *
 * @return array<array-key, mixed> the item that MCP gives
 */
function importRunTwins(string $account, string $token, array $ids, array $parent): array
{
    $mcp = importData(importCall($token, 'run', ['id' => $ids[0]] + $parent));
    $rest = Fixtures::get()->nativeAs($account, 'POST', 'imports/' . $ids[1], $parent);
    expect($rest->status)->toBe(200, $rest->body);
    // A page also gives its ID as page_id.
    $other = array_flip(['id', 'page_id', 'slug', 'created_at', 'updated_at', 'priority']);

    expect(array_keys($mcp))->toBe(array_keys($rest->json()))
        ->and(array_diff_key($mcp, $other))->toBe(array_diff_key($rest->json(), $other))
        ->and(Database::rows('imports', ['id' => $ids[0]]))->toBe([])
        ->and(Database::rows('imports', ['id' => $ids[1]]))->toBe([]);

    return $mcp;
}

/**
 * Lists the imports of the account and reads each import by MCP, as REST does.
 *
 * @param list<int> $ids
 */
function expectImportReads(string $account, string $token, array $ids): void
{
    $fixtures = Fixtures::get();
    $list = importData(importCall($token, 'list', ['sort' => 'id']));
    expect($list)->toBe($fixtures->nativeReadAs($account, 'imports?sort=id')->json())
        ->and(array_column(Json::array($list, 'data'), 'id'))->toContain(...$ids);

    foreach ($ids as $id) {
        $read = importData(importCall($token, 'read', ['id' => $id]));
        expect($read)->toBe($fixtures->nativeReadAs($account, 'imports/' . $id)->json())
            ->and(Json::get($read, 'details'))->toBeArray();
    }
}

/**
 * A book and a chapter in it for the import of a chapter and a page.
 *
 * @return array{book: int, chapter: int}
 */
function importDestination(string $name): array
{
    $fixtures = Fixtures::get();
    $book = Json::int($fixtures->nativeApi('POST', 'books', ['name' => $name])->json(), 'id');
    $chapter = Json::int($fixtures->nativeApi('POST', 'chapters', ['book_id' => $book, 'name' => $name . ' chapter'])->json(), 'id');

    return ['book' => $book, 'chapter' => $chapter];
}

/**
 * Reads the imported book, chapter and page by MCP.
 *
 * @param array<'book'|'chapter'|'page', array<array-key, mixed>> $items
 */
function expectImportedContent(string $token, string $name, array $items): void
{
    $book = Mcp::result(Mcp::callTool($token, 'bookstack_books_read', ['id' => Json::int($items['book'], 'id')]));
    expect(Json::get($book, 'structuredContent.name'))->toBe($name)
        ->and(Json::get($book, 'structuredContent.contents.0.name'))->toBe($name . ' chapter')
        ->and(Json::get($book, 'structuredContent.contents.0.pages.0.name'))->toBe($name . ' page');

    $chapter = Mcp::result(Mcp::callTool($token, 'bookstack_chapters_read', ['id' => Json::int($items['chapter'], 'id')]));
    expect(Json::get($chapter, 'structuredContent.pages.0.name'))->toBe($name . ' page');

    $page = Mcp::result(Mcp::callTool($token, 'bookstack_pages_read', ['id' => Json::int($items['page'], 'id')]));
    expect(Json::string($page, 'structuredContent.html'))->toContain('Imported text of ' . $name);
}

it('uploads, lists, reads and runs book, chapter and page imports as REST does, and the content is readable', function (): void {
    $name = 'Import cycle ' . bin2hex(random_bytes(4));
    $zips = importZips($name);
    $token = OAuth::token('importer', OAuth::WRITE)->accessToken;
    $twins = [
        'book' => importTwins('importer', $token, 'book', $zips['book']),
        'chapter' => importTwins('importer', $token, 'chapter', $zips['chapter']),
        'page' => importTwins('importer', $token, 'page', $zips['page']),
    ];
    expectImportReads('importer', $token, array_column($twins, 0));

    $destination = importDestination($name . ' destination');
    $items = [
        'book' => importRunTwins('importer', $token, $twins['book'], []),
        'chapter' => importRunTwins('importer', $token, $twins['chapter'], ['parent_type' => 'book', 'parent_id' => $destination['book']]),
        'page' => importRunTwins('importer', $token, $twins['page'], ['parent_type' => 'chapter', 'parent_id' => $destination['chapter']]),
    ];

    expect([Json::get($items['chapter'], 'book_id'), Json::get($items['page'], 'chapter_id')])->toBe([$destination['book'], $destination['chapter']]);
    expectImportedContent($token, $name, $items);
});

it('deletes a pending import as REST does', function (): void {
    $zips = importZips('Import deletion ' . bin2hex(random_bytes(4)));
    $token = OAuth::token('importer', OAuth::WRITE)->accessToken;
    [$mcp, $rest] = importTwins('importer', $token, 'page', $zips['page']);
    $entities = count(Database::rows('entities'));

    $result = importCall($token, 'delete', ['id' => $mcp]);
    $native = Fixtures::get()->nativeAs('importer', 'DELETE', 'imports/' . $rest);

    expect([$native->status, $native->body])->toBe([204, ''])
        ->and(Json::get($result, 'isError'))->toBeFalse(Json::encode($result))
        ->and(Json::get($result, 'content.0.text'))->toBe('Done.')
        ->and(Database::rows('imports', ['id' => $mcp]))->toBe([])
        ->and(Database::rows('imports', ['id' => $rest]))->toBe([])
        ->and(count(Database::rows('entities')))->toBe($entities);
    expectImportError(importCall($token, 'read', ['id' => $mcp]), importRefusal(Fixtures::get()->nativeReadAs('importer', 'imports/' . $mcp)));
});

it('refuses each import tool as REST does without permission to import content', function (): void {
    $zips = importZips('Import without permission ' . bin2hex(random_bytes(4)));
    $upload = importUpload('importer', 'book.zip', $zips['book']);
    expect($upload->status)->toBe(200, $upload->body);
    $id = Json::int($upload->json(), 'id');
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $before = importState();

    foreach (['list' => ['GET', 'imports', []], 'read' => ['GET', 'imports/' . $id, ['id' => $id]], 'run' => ['POST', 'imports/' . $id, ['id' => $id]], 'delete' => ['DELETE', 'imports/' . $id, ['id' => $id]]] as $action => [$method, $path, $arguments]) {
        $rest = Fixtures::get()->nativeAs('writer', $method, $path);
        expect($rest->status)->toBe(403, $action);
        expectImportError(importCall($token, $action, $arguments), importRefusal($rest));
    }

    $rest = importUpload('writer', 'book.zip', $zips['book']);
    expect($rest->status)->toBe(403);
    expectImportError(importCall($token, 'create', importFile('book.zip', $zips['book'])), importRefusal($rest));
    expect(importState())->toBe($before);
});

it('lists pending imports for each owner and for the settings manager as REST does', function (): void {
    $host = Fixtures::get();
    $name = 'Import visibility ' . bin2hex(random_bytes(4));
    $bytes = importZipWithData(json_encode(['book' => ['name' => $name]], JSON_THROW_ON_ERROR));
    $query = ['sort' => 'id', 'filter' => ['name' => $name]];
    $first = Json::int(importUpload('importer', 'first.zip', $bytes)->json(), 'id');
    $second = Json::int(importUpload('importview', 'second.zip', $bytes)->json(), 'id');
    $before = importState();
    $user = 'users/' . $host->userId('settings');
    $settings = $host->roleId('settings');

    try {
        expect($host->nativeApi('PUT', $user, ['roles' => [$settings, $host->roleId('importview')]])->status)->toBe(200);
        foreach (['importer' => [$first], 'importview' => [$second], 'settings' => [$first, $second]] as $account => $expected) {
            $token = OAuth::token($account, OAuth::READ)->accessToken;
            $rest = $host->nativeReadAs($account, 'imports?' . http_build_query($query));
            $list = importData(importCall($token, 'list', $query));
            $ids = array_column(Json::array($list, 'data'), 'id');

            expect($rest->status)->toBe(200)
                ->and($list)->toBe($rest->json())
                ->and($ids)->toBe($expected, $account)
                ->and(importState())->toBe($before);
        }
    } finally {
        $restored = $host->nativeApi('PUT', $user, ['roles' => [$settings]]);
    }

    expect($restored->status)->toBe(200);
});

it('refuses a valid ZIP above the BookStack limit as REST does and keeps the stored state', function (): void {
    $token = OAuth::token('importer', OAuth::WRITE)->accessToken;
    $before = importState();
    $bytes = importZipWithData('{"book":{"name":"Large book"}}', HTTP_IMPORT_BOOKSTACK_LIMIT);
    expect(strlen($bytes))->toBeGreaterThan(HTTP_IMPORT_BOOKSTACK_LIMIT)->toBeLessThanOrEqual(HTTP_IMPORT_MODULE_LIMIT);

    $rest = importUpload('importer', 'import.zip', $bytes);
    expect($rest->status)->toBe(422)
        ->and(Json::string($rest->json(), 'error.validation.file.0'))->toContain('1000 kilobytes');
    expectImportError(importCall($token, 'create', importFile('import.zip', $bytes)), importRefusal($rest));
    expect(importState())->toBe($before);
});

it('refuses a file that is not a valid ZIP import, or that is above a limit, as REST does without storing an import', function (): void {
    $token = OAuth::token('importer', OAuth::WRITE)->accessToken;
    $before = importState();
    $files = [
        'not a ZIP file' => "Plain text, not a ZIP file.\n",
        'unreadable data.json' => importZipWithData('{"book": '),
        'book without a name' => importZipWithData('{"book": {"id": 1}}'),
    ];

    foreach ($files as $case => $bytes) {
        $rest = importUpload('importer', 'import.zip', $bytes);
        expect($rest->status)->toBe(422, $case);
        expectImportError(importCall($token, 'create', importFile('import.zip', $bytes)), importRefusal($rest));
    }

    expectImportError(
        importCall($token, 'create', importFile('import.zip', random_bytes(HTTP_IMPORT_MODULE_LIMIT + 1))),
        'The file has 1048577 bytes. The limit is 1048576 bytes.',
    );
    expect(importState())->toBe($before);
});

/**
 * Runs a pending import by MCP and by REST with arguments that BookStack
 * refuses. The error is the error of REST, and the import stays pending.
 *
 * @param array<string, int|string> $parent
 */
function expectImportRunRefusal(string $account, string $token, int $id, array $parent, int $status): HttpResponse
{
    $before = importState();
    $result = importCall($token, 'run', ['id' => $id] + $parent);
    expect(importState())->toBe($before);
    $rest = Fixtures::get()->nativeAs($account, 'POST', 'imports/' . $id, $parent);

    expect($rest->status)->toBe($status, $rest->body)
        ->and(importState())->toBe($before)
        ->and(importData(importCall($token, 'read', ['id' => $id])))->toBe(Fixtures::get()->nativeReadAs($account, 'imports/' . $id)->json());
    expectImportError($result, importRefusal($rest));

    return $rest;
}

it('refuses to run a page import without a parent, with a missing parent or with a parent where the account cannot create, as REST does', function (): void {
    $zips = importZips('Import run refusal ' . bin2hex(random_bytes(4)));
    $importer = OAuth::token('importer', OAuth::WRITE)->accessToken;
    $viewer = OAuth::token('importview', OAuth::WRITE)->accessToken;
    $own = Json::int(importData(importCall($importer, 'create', importFile('page.zip', $zips['page']))), 'id');
    $other = Json::int(importData(importCall($viewer, 'create', importFile('page.zip', $zips['page']))), 'id');

    expectImportRunRefusal('importer', $importer, $own, [], 422);
    expectImportRunRefusal('importer', $importer, $own, ['parent_type' => 'book', 'parent_id' => 999_999_999], 500);
    expectImportRunRefusal('importview', $viewer, $other, ['parent_type' => 'book', 'parent_id' => Fixtures::get()->bookId()], 500);
    expect(Database::rows('imports', ['id' => $own]))->toHaveCount(1)
        ->and(Database::rows('imports', ['id' => $other]))->toHaveCount(1);
});

/** The portable ZIP export of a page that has a link attachment, made by the admin. */
function importZipOfPageWithAttachment(string $name): string
{
    $fixtures = Fixtures::get();
    $destination = importDestination($name);
    $page = Json::int($fixtures->nativeApi('POST', 'pages', ['chapter_id' => $destination['chapter'], 'name' => $name . ' page', 'markdown' => 'Text of ' . $name])->json(), 'id');
    $attachment = $fixtures->nativeApi('POST', 'attachments', ['uploaded_to' => $page, 'name' => $name . ' link', 'link' => 'https://example.test/' . bin2hex(random_bytes(4))]);
    expect($attachment->status)->toBe(200, $attachment->body);
    $export = $fixtures->nativeApi('GET', 'pages/' . $page . '/export/zip');
    expect($export->status)->toBe(200, $export->body);

    return $export->body;
}

it('refuses to run a page import with an attachment without the permission to create attachments, as REST does', function (): void {
    $name = 'Import attachment refusal ' . bin2hex(random_bytes(4));
    $bytes = importZipOfPageWithAttachment($name);
    $token = OAuth::token('importer', OAuth::WRITE)->accessToken;
    $id = Json::int(importData(importCall($token, 'create', importFile('page.zip', $bytes))), 'id');
    $destination = importDestination($name . ' destination');

    $rest = expectImportRunRefusal('importer', $token, $id, ['parent_type' => 'chapter', 'parent_id' => $destination['chapter']], 500);
    expect($rest->body)->toContain('You are lacking the required permission to create attachments.')
        ->and(Database::rows('imports', ['id' => $id]))->toHaveCount(1);
});

it('refuses to upload, run or delete an import with a read token before BookStack', function (): void {
    $zips = importZips('Import with a read token ' . bin2hex(random_bytes(4)));
    $upload = importUpload('importer', 'book.zip', $zips['book']);
    expect($upload->status)->toBe(200, $upload->body);
    $id = Json::int($upload->json(), 'id');
    $token = OAuth::token('importer', OAuth::READ)->accessToken;
    $before = importState();

    foreach (['create' => importFile('book.zip', $zips['book']), 'run' => ['id' => $id], 'delete' => ['id' => $id]] as $action => $arguments) {
        $response = Mcp::callTool($token, 'bookstack_imports_' . $action, $arguments);
        expect($response->status)->toBe(403, $action)
            ->and($response->header('WWW-Authenticate'))->toContain('error="insufficient_scope"')->toContain('scope="mcp:read mcp:write"');
    }

    expect(importState())->toBe($before);
    expectImportReads('importer', $token, [$id]);
});

it('explains import access, runs and permanent deletion before consent', function (): void {
    $read = OAuth::code('importer', OAuth::READ)['consent'];
    $write = OAuth::code('importer', OAuth::WRITE)['consent'];

    expect($read)->toContain('and imports');
    expect($read)->not->toContain('permanently deletes imports');
    expect($write)->toContain('upload, run, and delete imports', 'permanently deletes imports');
});
