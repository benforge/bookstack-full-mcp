<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\Multipart;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\Png;

/*
 * The cover images of books and shelves. Each MCP call has a twin call
 * through REST, with the native token of the same account. The cover goes to
 * MCP in base64 and to REST in a multipart form. The checks compare the
 * results, the SHA-256 of the stored cover files, the refusals, and the rows
 * of the images table.
 */

/** FILE_UPLOAD_SIZE_LIMIT=1 of the test instance: BookStack accepts an image of 1000 KB. */
const HTTP_COVER_UPLOAD_LIMIT = 1024000;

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
 * Sends a cover as the writer through REST, in a multipart form.
 *
 * @param array<string, int|string> $fields
 */
function httpCoverUpload(string $path, array $fields, string $fileName, string $bytes): HttpResponse
{
    $fixtures = Fixtures::get();

    return Multipart::send($fixtures->baseUrl() . '/api/' . $path, $fixtures->nativeHeaders('writer'), $fields, $fileName, $bytes, 'image');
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
 * Replaces the cover of both twins, and clears their tags and shelf links in
 * the same MCP call. A JSON update through REST clears them for the REST twin.
 *
 * @param array{mcp: int, rest: int} $ids
 * @param list<string> $oldFiles
 */
function expectCoverReplaced(string $token, string $resource, array $ids, array $oldFiles): void
{
    $fixtures = Fixtures::get();
    $links = $resource === 'shelves' ? 'books' : 'default_template_id';
    foreach ($ids as $id) {
        $set = ['tags' => [['name' => 'Kind', 'value' => 'Old']]] + ($resource === 'shelves' ? ['books' => [$fixtures->bookId()]] : []);
        expect($fixtures->nativeAs('writer', 'PUT', $resource . '/' . $id, $set)->status)->toBe(200);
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

    return sprintf('BookStack returned HTTP %d: %s', $rest->status, is_string($message) ? $message : '');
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
 * to update the twins.
 *
 * @param array{mcp: int, rest: int} $ids
 */
function expectRefusedCover(string $token, string $resource, array $ids, string $name, string $fileName, string $bytes, string $case): void
{
    $file = httpCoverFile($fileName, $bytes);
    $created = httpCoverCall($token, $resource, 'create', ['name' => $name, 'image' => $file]);
    $restCreate = httpCoverUpload($resource, ['name' => $name], $fileName, $bytes);
    $updated = httpCoverCall($token, $resource, 'update', ['id' => $ids['mcp'], 'name' => $name, 'image' => $file]);
    $restUpdate = httpCoverUpload($resource . '/' . $ids['rest'], ['_method' => 'PUT', 'name' => $name], $fileName, $bytes);

    foreach ([[$created, $restCreate], [$updated, $restUpdate]] as [$mcp, $rest]) {
        expect($rest->status)->toBe(422, $case . ': ' . $rest->body)
            ->and(Json::get($rest->json(), 'error.validation.image'))->toBeArray($case);
        expectCoverError($mcp, httpCoverRefusal($rest), $case);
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
        'a text file' => ['notes.txt', 'Plain text, not an image.'],
        'a text file with an image name' => ['cover.png', 'Plain text, not an image.'],
        'an SVG image' => ['cover.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"></svg>'],
        'an image above the upload limit of BookStack' => ['large.png', Png::ofSize(HTTP_COVER_UPLOAD_LIMIT + 1000)],
    ] as $case => [$fileName, $bytes]) {
        expectRefusedCover($token, $resource, $ids, $name, $fileName, $bytes, $case);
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
