<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Http;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\Multipart;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\Png;
use BookStackFullMcp\Tests\Http\Support\Script;

/*
 * The cover images of books and shelves. Each MCP call has a twin call
 * through REST, with the native token of the same account. The cover goes to
 * MCP in base64 and to REST in a multipart form. The checks compare the
 * results, the SHA-256 of the stored cover files, the refusals, and the rows
 * of the images table.
 */

/** FILE_UPLOAD_SIZE_LIMIT=1 of the test instance: BookStack accepts an image of 1000 KB. */
const HTTP_COVER_UPLOAD_LIMIT = 1024000;

/** The refusal of the module for a file that the image processing of BookStack cannot decode. */
const HTTP_COVER_UNREADABLE = 'BookStack cannot read the file as an image. Send a complete JPEG, PNG, GIF, WebP or AVIF file.';

/** The type of the cover images of each resource in the images table. */
const HTTP_COVER_TYPES = ['books' => 'cover_book', 'shelves' => 'cover_bookshelf'];

/**
 * @param array<string, mixed> $arguments
 *
 * @return array<array-key, mixed>
 */
function httpCoverCall(string $token, string $resource, string $action, array $arguments): array
{
    return Mcp::result(Mcp::callTool($token, 'bookstack_' . $resource . '_' . $action, $arguments));
}

/**
 * @param array<array-key, mixed> $result
 *
 * @return array<array-key, mixed>
 */
function httpCoverData(array $result): array
{
    expect(Json::get($result, 'isError'))->toBeFalse(Json::encode($result));

    return Json::array($result, 'structuredContent');
}

/**
 * Sends a cover through REST, in a multipart form, as the writer or as another account.
 *
 * @param array<string, int|string> $fields
 */
function httpCoverUpload(string $path, array $fields, string $fileName, string $bytes, string $account = 'writer'): HttpResponse
{
    $fixtures = Fixtures::get();

    return Multipart::send($fixtures->baseUrl() . '/api/' . $path, $fixtures->nativeHeaders($account), $fields, $fileName, $bytes, 'image');
}

/**
 * @return array{name: string, content_base64: string}
 */
function httpCoverFile(string $fileName, string $bytes): array
{
    return ['name' => $fileName, 'content_base64' => base64_encode($bytes)];
}

/**
 * The book or shelf as the writer reads it through REST.
 *
 * @return array<array-key, mixed>
 */
function httpCoverEntity(string $resource, int $id): array
{
    $response = Fixtures::get()->nativeReadAs('writer', $resource . '/' . $id);
    expect($response->status)->toBe(200);

    return $response->json();
}

/**
 * The stored file of the cover of a book or shelf, or null without a cover.
 */
function httpCoverStoredFile(string $resource, int $id): ?string
{
    $path = Json::get(httpCoverEntity($resource, $id), 'cover.path');

    return is_string($path) ? Fixtures::get()->instancePath() . '/public' . $path : null;
}

/**
 * The cover image rows of a book or shelf.
 *
 * @return list<array<string, mixed>>
 */
function httpCoverRows(string $resource, int $id): array
{
    return Database::rows('images', ['type' => HTTP_COVER_TYPES[$resource], 'uploaded_to' => $id]);
}

/**
 * The fields of a cover that do not depend on the call.
 *
 * @param array<array-key, mixed> $entity
 *
 * @return array<array-key, mixed>
 */
function httpCoverFields(array $entity): array
{
    $cover = Json::get($entity, 'cover');

    return is_array($cover) ? array_diff_key($cover, array_flip(['id', 'path', 'url', 'uploaded_to', 'created_at', 'updated_at'])) : [];
}

/**
 * Checks that both twins have one cover with the bytes of the file, and
 * gives the stored files.
 *
 * @param array{mcp: int, rest: int} $ids
 *
 * @return list<string>
 */
function expectCoverTwins(string $resource, array $ids, string $fileName, string $bytes): array
{
    $files = [];

    foreach ($ids as $id) {
        $file = httpCoverStoredFile($resource, $id);
        expect($file)->toBeString()
            ->and(is_string($file) ? hash_file('sha256', $file) : null)->toBe(hash('sha256', $bytes))
            ->and(Json::get(httpCoverEntity($resource, $id), 'cover.name'))->toBe($fileName)
            ->and(httpCoverRows($resource, $id))->toHaveCount(1);
        $files[] = (string) $file;
    }

    expect(httpCoverFields(httpCoverEntity($resource, $ids['mcp'])))->toBe(httpCoverFields(httpCoverEntity($resource, $ids['rest'])));

    return $files;
}

/**
 * Creates a book or shelf with a cover through MCP and its twin through REST.
 *
 * @return array{mcp: int, rest: int}
 */
function httpCoverCreateTwins(string $token, string $resource, string $suffix, string $bytes): array
{
    $mcp = httpCoverData(httpCoverCall($token, $resource, 'create', ['name' => 'MCP cover ' . $suffix, 'image' => httpCoverFile('cover.png', $bytes)]));
    $rest = httpCoverUpload($resource, ['name' => 'REST cover ' . $suffix], 'cover.png', $bytes);
    expect($rest->status)->toBe(200, $rest->body)
        ->and(array_keys($mcp))->toBe(array_keys($rest->json()))
        ->and(httpCoverFields($mcp))->toBe(httpCoverFields($rest->json()))
        ->and(httpCoverFields($mcp))->not->toBe([]);

    return ['mcp' => Json::int($mcp, 'id'), 'rest' => Json::int($rest->json(), 'id')];
}

/**
 * A template page that the writer sees, for the default template of a book.
 * The REST API cannot mark a page as a template, so the test sets the flag in
 * the database.
 */
function httpCoverTemplate(): int
{
    $fixtures = Fixtures::get();
    $page = $fixtures->nativeApi('POST', 'pages', ['book_id' => $fixtures->bookId(), 'name' => 'Cover template ' . bin2hex(random_bytes(4)), 'html' => '<p>Template</p>']);
    expect($page->status)->toBe(200, $page->body);
    $id = Json::int($page->json(), 'id');
    $statement = Database::pdo()->prepare('UPDATE `' . $fixtures->database()['prefix'] . 'entity_page_data` SET `template` = 1 WHERE `page_id` = ?');
    expect($statement->execute([$id]))->toBeTrue()
        ->and($statement->rowCount())->toBe(1);

    return $id;
}

/**
 * Replaces the cover of both twins, and clears their tags and their shelf
 * books or default template in the same MCP call. A JSON update through REST
 * clears them for the REST twin.
 *
 * @param array{mcp: int, rest: int} $ids
 * @param list<string> $oldFiles
 */
function expectCoverReplaced(string $token, string $resource, array $ids, array $oldFiles): void
{
    $fixtures = Fixtures::get();
    $links = $resource === 'shelves' ? 'books' : 'default_template_id';
    $linked = $resource === 'shelves' ? [$fixtures->bookId()] : httpCoverTemplate();
    foreach ($ids as $id) {
        expect($fixtures->nativeAs('writer', 'PUT', $resource . '/' . $id, ['tags' => [['name' => 'Kind', 'value' => 'Old']], $links => $linked])->status)->toBe(200);
        $set = Json::get(httpCoverEntity($resource, $id), $links);
        expect(is_array($set) ? array_column($set, 'id') : $set)->toBe($linked);
    }

    $empty = $resource === 'shelves' ? [] : null;
    $cleared = ['tags' => [], $links => $empty];
    $bytes = Png::random();
    $mcp = httpCoverData(httpCoverCall($token, $resource, 'update', ['id' => $ids['mcp'], 'image' => httpCoverFile('replaced.png', $bytes)] + $cleared));
    $rest = httpCoverUpload($resource . '/' . $ids['rest'], ['_method' => 'PUT'], 'replaced.png', $bytes);
    expect($rest->status)->toBe(200, $rest->body)
        ->and($fixtures->nativeAs('writer', 'PUT', $resource . '/' . $ids['rest'], $cleared)->status)->toBe(200)
        ->and(Json::get($mcp, 'id'))->toBe($ids['mcp']);
    expectCoverTwins($resource, $ids, 'replaced.png', $bytes);

    foreach ($ids as $id) {
        $state = httpCoverEntity($resource, $id);
        expect(Json::array($state, 'tags'))->toBe([])
            ->and(Json::get($state, $links))->toBe($empty);
    }

    expect(array_map(file_exists(...), $oldFiles))->toBe([false, false]);
}

/**
 * Removes the cover of both twins with null, and checks that BookStack
 * deletes the image rows and the stored files.
 *
 * @param array{mcp: int, rest: int} $ids
 */
function expectCoverRemoved(string $token, string $resource, array $ids): void
{
    $files = array_map(static fn (int $id): ?string => httpCoverStoredFile($resource, $id), array_values($ids));
    $removed = httpCoverData(httpCoverCall($token, $resource, 'update', ['id' => $ids['mcp'], 'image' => null]));
    expect(Fixtures::get()->nativeAs('writer', 'PUT', $resource . '/' . $ids['rest'], ['image' => null])->status)->toBe(200)
        ->and(Json::get($removed, 'cover'))->toBeNull();

    foreach ($ids as $id) {
        expect(Json::get(httpCoverEntity($resource, $id), 'cover'))->toBeNull()
            ->and(httpCoverRows($resource, $id))->toBe([]);
    }

    expect(array_map(static fn (?string $file): bool => is_string($file) && file_exists($file), $files))->toBe([false, false]);
}

it('creates, replaces and removes the cover of a book and a shelf with the same stored bytes as REST', function (string $resource): void {
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $first = Png::random();
    $ids = httpCoverCreateTwins($token, $resource, bin2hex(random_bytes(4)), $first);
    $files = expectCoverTwins($resource, $ids, 'cover.png', $first);

    expectCoverReplaced($token, $resource, $ids, $files);
    expectCoverRemoved($token, $resource, $ids);
})->with(['books', 'shelves']);

/**
 * The text of a refusal as the MCP result gives it, from the REST twin.
 */
function httpCoverRefusal(HttpResponse $rest): string
{
    $message = Json::get($rest->json(), 'error.message');

    return sprintf('BookStack returned HTTP %d: %s', $rest->status, (is_string($message) ? $message : '') . $rest->validationDetails());
}

/**
 * @param array<array-key, mixed> $result
 */
function expectCoverError(array $result, string $text, string $case): void
{
    expect(Json::get($result, 'isError'))->toBeTrue($case . ': ' . Json::encode($result))
        ->and(Json::get($result, 'structuredContent'))->toBeNull()
        ->and(Json::string($result, 'content.0.text'))->toBe($text, $case);
}

/**
 * Sends a refused cover through MCP and REST, to create a book or shelf and
 * to update the twins. The MCP result gives the refusal of REST, or the
 * text of the module when it refuses the file first.
 *
 * @param array{mcp: int, rest: int} $ids
 */
function expectRefusedCover(string $token, string $resource, array $ids, string $name, string $fileName, string $bytes, string $case, ?string $text = null): void
{
    $file = httpCoverFile($fileName, $bytes);
    $created = httpCoverCall($token, $resource, 'create', ['name' => $name, 'image' => $file]);
    $restCreate = httpCoverUpload($resource, ['name' => $name], $fileName, $bytes);
    $updated = httpCoverCall($token, $resource, 'update', ['id' => $ids['mcp'], 'name' => $name, 'image' => $file]);
    $restUpdate = httpCoverUpload($resource . '/' . $ids['rest'], ['_method' => 'PUT', 'name' => $name], $fileName, $bytes);

    foreach ([[$created, $restCreate], [$updated, $restUpdate]] as [$mcp, $rest]) {
        expect($rest->status)->toBe(422, $case . ': ' . $rest->body)
            ->and(Json::get($rest->json(), 'error.validation.image'))->toBeArray($case);
        expectCoverError($mcp, $text ?? httpCoverRefusal($rest), $case);
    }
}

it('refuses a cover that is not an accepted image or that is above a limit, as REST does, without a change', function (string $resource): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $ids = httpCoverCreateTwins($token, $resource, $suffix, Png::random());
    $before = static fn (): array => array_map(static fn (int $id): array => [httpCoverEntity($resource, $id), httpCoverRows($resource, $id)], $ids);
    $state = $before();
    $images = count(Database::rows('images'));
    $name = 'Refused cover ' . $suffix;

    foreach ([
        'a text file' => ['notes.txt', 'Plain text, not an image.', HTTP_COVER_UNREADABLE],
        'a text file with an image name' => ['cover.png', 'Plain text, not an image.', HTTP_COVER_UNREADABLE],
        'an SVG image' => ['cover.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>', HTTP_COVER_UNREADABLE],
        'an image above the upload limit of BookStack' => ['large.png', Png::ofSize(HTTP_COVER_UPLOAD_LIMIT + 1000), null],
    ] as $case => [$fileName, $bytes, $text]) {
        expectRefusedCover($token, $resource, $ids, $name, $fileName, $bytes, $case, $text);
    }

    $limit = 'The file has 1048577 bytes. The limit is 1048576 bytes.';
    foreach (['create' => ['name' => $name], 'update' => ['id' => $ids['mcp'], 'name' => $name]] as $action => $fields) {
        expectCoverError(httpCoverCall($token, $resource, $action, $fields + ['image' => httpCoverFile('huge.png', Png::ofSize(1048577))]), $limit, $action);
        expectCoverError(httpCoverCall($token, $resource, $action, $fields + ['image' => ['name' => 'a.png', 'content_base64' => "QUJD\nQUJD"]]), 'The file content is not valid base64.', $action);
    }

    expect($before())->toBe($state)
        ->and(count(Database::rows('images')))->toBe($images)
        ->and(Json::get($fixtures->nativeReadAs('writer', $resource . '?' . http_build_query(['filter' => ['name' => $name]]))->json(), 'total'))->toBe(0);
})->with(['books', 'shelves']);

/**
 * The start of a PNG file: the signature and the header, without the image
 * data. BookStack accepts the file type, but cannot decode the image.
 */
function httpCoverIncompletePng(): string
{
    return substr(Png::random(), 0, 33);
}

/**
 * A grey PNG image of 900 x 600 pixels, with uncompressed image data.
 * BookStack resizes a cover of this width. The resized copy is smaller than
 * the file, so BookStack stores the copy.
 */
function httpCoverLargePng(): string
{
    $row = "\0";
    for ($x = 0; $x < 900; ++$x) {
        $row .= chr(intdiv($x * 255, 899));
    }

    $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    $data = gzcompress(str_repeat($row, 600), 0);

    return "\x89PNG\r\n\x1a\n"
        . $chunk('IHDR', pack('NNCCCCC', 900, 600, 8, 0, 0, 0, 0))
        . $chunk('IDAT', is_string($data) ? $data : '')
        . $chunk('IEND', '');
}

/**
 * The SHA-256 of the stored cover file of a book or shelf.
 */
function httpCoverHash(string $resource, int $id): ?string
{
    $file = httpCoverStoredFile($resource, $id);

    $hash = is_string($file) && is_file($file) ? hash_file('sha256', $file) : false;

    return is_string($hash) ? $hash : null;
}

/**
 * A book or shelf of the writer with a cover, a tag and, for a shelf, a book.
 */
function httpCoverKeptTarget(string $token, string $resource, string $suffix): int
{
    $fixtures = Fixtures::get();
    $id = Json::int(httpCoverData(httpCoverCall($token, $resource, 'create', ['name' => 'Kept cover ' . $suffix, 'image' => httpCoverFile('cover.png', Png::random())])), 'id');
    $links = ['tags' => [['name' => 'Kind', 'value' => 'Kept']]] + ($resource === 'shelves' ? ['books' => [$fixtures->bookId()]] : []);
    expect($fixtures->nativeAs('writer', 'PUT', $resource . '/' . $id, $links)->status)->toBe(200);

    return $id;
}

it('refuses an image that BookStack cannot decode before any change', function (string $resource): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $id = httpCoverKeptTarget($token, $resource, $suffix);
    $state = static fn (): array => [httpCoverEntity($resource, $id), httpCoverRows($resource, $id), httpCoverHash($resource, $id)];
    $before = $state();
    $images = count(Database::rows('images'));
    $name = 'Unreadable cover ' . $suffix;
    $file = httpCoverFile('cover.png', httpCoverIncompletePng());

    $updated = httpCoverCall($token, $resource, 'update', ['id' => $id, 'name' => $name, 'image' => $file]);
    $created = httpCoverCall($token, $resource, 'create', ['name' => $name, 'image' => $file]);

    expect($state())->toBe($before)
        ->and($before[2])->toBeString()
        ->and(Json::array($before[0], 'tags'))->not->toBe([])
        ->and(count(Database::rows('images')))->toBe($images)
        ->and(Json::get($fixtures->nativeReadAs('writer', $resource . '?' . http_build_query(['filter' => ['name' => $name]]))->json(), 'total'))->toBe(0);
    expectCoverError($updated, HTTP_COVER_UNREADABLE, 'update');
    expectCoverError($created, HTTP_COVER_UNREADABLE, 'create');
})->with(['books', 'shelves']);

/**
 * A book or shelf without a cover that only the admin sees.
 */
function httpCoverHiddenTarget(string $resource, string $suffix): int
{
    $fixtures = Fixtures::get();
    $id = Json::int($fixtures->nativeApi('POST', $resource, ['name' => 'Hidden cover ' . $suffix])->json(), 'id');
    $none = ['view' => false, 'create' => false, 'update' => false, 'delete' => false];
    $type = $resource === 'shelves' ? 'bookshelf' : 'book';
    expect($fixtures->nativeApi('PUT', 'content-permissions/' . $type . '/' . $id, [
        'fallback_permissions' => ['inheriting' => false] + $none,
    ])->status)->toBe(200);

    return $id;
}

/**
 * Sends the same cover through MCP and REST as one account: to create a book
 * or shelf without an id, else to update it.
 *
 * @return array{array<array-key, mixed>, HttpResponse}
 */
function httpCoverTwinCalls(string $token, string $account, string $resource, ?int $id, string $name, string $bytes): array
{
    $file = httpCoverFile('cover.png', $bytes);

    if ($id === null) {
        return [httpCoverCall($token, $resource, 'create', ['name' => $name, 'image' => $file]), httpCoverUpload($resource, ['name' => $name], 'cover.png', $bytes, $account)];
    }

    return [
        httpCoverCall($token, $resource, 'update', ['id' => $id, 'name' => $name, 'image' => $file]),
        httpCoverUpload($resource . '/' . $id, ['_method' => 'PUT', 'name' => $name], 'cover.png', $bytes, $account),
    ];
}

/*
 * The refused calls of an account without the right to change the target,
 * or that does not see it. If the module decoded the cover, the result would
 * be HTTP_COVER_UNREADABLE.
 */
it('gives the refusal of REST for the rights and the visibility before it decodes a cover', function (string $resource, string $account, string $target, int $status): void {
    $fixtures = Fixtures::get();
    $suffix = bin2hex(random_bytes(4));
    $writer = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $visible = httpCoverKeptTarget($writer, $resource, $suffix);
    $hidden = httpCoverHiddenTarget($resource, $suffix);
    $state = static fn (): array => [
        httpCoverEntity($resource, $visible), httpCoverRows($resource, $visible), httpCoverHash($resource, $visible),
        $fixtures->nativeApi('GET', $resource . '/' . $hidden)->json(), httpCoverRows($resource, $hidden),
    ];
    $before = $state();
    $images = count(Database::rows('images'));
    $name = 'Refused cover ' . $suffix;
    $bytes = httpCoverIncompletePng();
    $token = $account === 'writer' ? $writer : OAuth::token($account, OAuth::WRITE)->accessToken;

    $id = ['visible' => $visible, 'hidden' => $hidden, 'new' => null][$target];
    [$mcp, $rest] = httpCoverTwinCalls($token, $account, $resource, $id, $name, $bytes);
    expect($rest->status)->toBe($status, $rest->body);
    expectCoverError($mcp, httpCoverRefusal($rest), $target);
    expect($state())->toBe($before)
        ->and($before[2])->toBeString()
        ->and(Json::array($before[0], 'tags'))->not->toBe([])
        ->and(count(Database::rows('images')))->toBe($images)
        ->and(Json::get($fixtures->nativeApi('GET', $resource . '?' . http_build_query(['filter' => ['name' => $name]]))->json(), 'total'))->toBe(0);
})->with(['books', 'shelves'])->with([
    'update without the right' => ['reader', 'visible', 403],
    'update of a hidden target without the right' => ['reader', 'hidden', 404],
    'update of a hidden target with the right' => ['writer', 'hidden', 404],
    'create without the right' => ['reader', 'new', 403],
]);

/*
 * BookStack counts each API request of a client address in its API limit
 * before the route. The MCP call reaches the native route with the address
 * of the MCP client. Above the limit, the module gives the refusal of the
 * limit and does not decode the cover. If it decoded the cover, the result
 * would be HTTP_COVER_UNREADABLE.
 */
it('gives the refusal of the BookStack API limit before it decodes a cover', function (string $resource): void {
    $fixtures = Fixtures::get();
    $address = Http::useNewSourceAddress();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $id = httpCoverKeptTarget($token, $resource, bin2hex(random_bytes(4)));
    $images = count(Database::rows('images'));
    $limit = static fn (string $action): string => Script::run('api-limit.php', [$fixtures->instancePath(), $address, $action]);

    $limit('fill');
    try {
        $calls = [httpCoverTwinCalls($token, 'writer', $resource, $id, 'Limited cover', httpCoverIncompletePng()), httpCoverTwinCalls($token, 'writer', $resource, null, 'Limited cover', httpCoverIncompletePng())];
    } finally {
        $limit('clear');
    }

    foreach ($calls as $case => [$mcp, $rest]) {
        expect($rest->status)->toBe(429, $rest->body);
        expectCoverError($mcp, httpCoverRefusal($rest), 'call ' . $case);
    }

    expect(count(Database::rows('images')))->toBe($images);
})->with(['books', 'shelves']);

it('stores the same resized cover as REST for a large image', function (string $resource): void {
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $bytes = httpCoverLargePng();
    $ids = httpCoverCreateTwins($token, $resource, bin2hex(random_bytes(4)), $bytes);
    $hashes = array_map(static fn (int $id): ?string => httpCoverHash($resource, $id), $ids);

    expect($hashes['mcp'])->toBeString()
        ->and($hashes['mcp'])->toBe($hashes['rest'])
        ->and($hashes['mcp'])->not->toBe(hash('sha256', $bytes));
})->with(['books', 'shelves']);
