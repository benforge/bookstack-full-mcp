<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/*
 * The attachment tools: links and files on pages. Each MCP call has a twin
 * call through REST, with the native token of the same account. A file goes
 * to MCP in base64 and to REST in a multipart form. The checks compare the
 * results, the SHA-256 of the bytes that come back, the refusals of BookStack
 * and of the module, and the rows of the attachments table.
 */

/** The module limit of a file, in bytes. */
const HTTP_ATTACHMENT_LIMIT = 1048576;

/** FILE_UPLOAD_SIZE_LIMIT=1 of the test instance: BookStack accepts 1000 KB. */
const HTTP_UPLOAD_LIMIT = 1024000;

/**
 * Creates a page through REST: as the writer in the book of the fixtures, or
 * as the admin in the hidden book.
 */
function httpAttachmentPage(string $name, bool $hidden = false): int
{
    $fixtures = Fixtures::get();
    $input = ['book_id' => $hidden ? $fixtures->hiddenParentId('book') : $fixtures->bookId(), 'name' => $name, 'html' => '<p>Attachment page.</p>'];
    $response = $hidden ? $fixtures->nativeApi('POST', 'pages', $input) : $fixtures->nativeAs('writer', 'POST', 'pages', $input);
    expect($response->status)->toBe(200);

    return Json::int($response->json(), 'id');
}

/**
 * Lets the writer view a page of the admin, but not update it.
 */
function httpAttachmentViewOnly(int $page): void
{
    $none = ['view' => false, 'create' => false, 'update' => false, 'delete' => false];
    $response = Fixtures::get()->nativeApi('PUT', 'content-permissions/page/' . $page, [
        'fallback_permissions' => ['inheriting' => false] + $none,
        'role_permissions' => [['role_id' => Fixtures::get()->roleId('writer'), 'view' => true] + $none],
    ]);
    expect($response->status)->toBe(200);
}

/**
 * The attachment rows of a page, read in the database of the test instance.
 *
 * @return list<array<string, mixed>>
 */
function httpAttachmentRows(int $page): array
{
    return Database::rows('attachments', ['uploaded_to' => $page]);
}

/**
 * The fields of a create or update result that do not depend on the call.
 *
 * @param array<array-key, mixed> $attachment
 *
 * @return array<array-key, mixed>
 */
function httpAttachmentFields(array $attachment): array
{
    return array_diff_key($attachment, array_flip(['id', 'order', 'created_at', 'updated_at']));
}

/**
 * @param array<string, mixed> $arguments
 *
 * @return array<array-key, mixed>
 */
function httpAttachmentCall(string $token, string $tool, array $arguments): array
{
    return Mcp::result(Mcp::callTool($token, $tool, $arguments));
}

/**
 * @param array<array-key, mixed> $result
 *
 * @return array<array-key, mixed>
 */
function httpAttachmentData(array $result): array
{
    expect(Json::get($result, 'isError'))->toBeFalse(Json::encode($result));

    return Json::array($result, 'structuredContent');
}

/**
 * The text of a refusal as the MCP result gives it, from the REST twin.
 */
function httpAttachmentRefusal(HttpResponse $rest): string
{
    $body = $rest->json();
    $message = Json::get($body, 'error.message') ?? Json::get($body, 'message');

    return sprintf('BookStack returned HTTP %d: %s', $rest->status, is_string($message) ? $message : '');
}

/**
 * @param array<array-key, mixed> $result
 */
function expectAttachmentError(array $result, string $text): void
{
    expect(Json::get($result, 'isError'))->toBeTrue(Json::encode($result))
        ->and(Json::get($result, 'structuredContent'))->toBeNull()
        ->and(Json::string($result, 'content.0.text'))->toBe($text);
}

/**
 * The temporary files of PHP in the temporary folder that the instance
 * shares with the checks, and that hold these bytes.
 *
 * @return list<string>
 */
function httpTemporaryCopies(string $bytes): array
{
    $hash = hash('sha256', $bytes);
    $files = glob(sys_get_temp_dir() . '/php*');

    return array_values(array_filter(is_array($files) ? $files : [], static fn (string $file): bool => is_file($file) && hash_file('sha256', $file) === $hash));
}

/**
 * The SHA-256 of the file in the content field of an attachment read.
 *
 * @param array<array-key, mixed> $read
 */
function httpAttachmentHash(array $read): string
{
    $bytes = base64_decode(Json::string($read, 'content'), true);

    return is_string($bytes) ? hash('sha256', $bytes) : 'not base64';
}

/**
 * The bytes of a file attachment, read through MCP and REST as the writer.
 *
 * @return array{mcp: array<array-key, mixed>, rest: array<array-key, mixed>}
 */
function httpAttachmentReads(string $token, int $id): array
{
    $rest = Fixtures::get()->nativeReadAs('writer', 'attachments/' . $id);
    expect($rest->status)->toBe(200);

    return [
        'mcp' => httpAttachmentData(httpAttachmentCall($token, 'bookstack_attachments_read', ['id' => $id])),
        'rest' => $rest->json(),
    ];
}

it('creates, reads, lists, updates and deletes a link attachment as REST does', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $page = httpAttachmentPage('Link attachments ' . $suffix);
    $input = ['uploaded_to' => $page, 'name' => 'Runbook ' . $suffix, 'link' => 'https://example.test/runbook?id=' . $suffix];

    $mcp = httpAttachmentData(httpAttachmentCall($token, 'bookstack_attachments_create', $input));
    $rest = $fixtures->nativeAs('writer', 'POST', 'attachments', $input);
    expect($rest->status)->toBe(200)
        ->and(httpAttachmentFields($mcp))->toBe(httpAttachmentFields($rest->json()))
        ->and($mcp['external'] ?? null)->toBeTrue()
        ->and($mcp['created_by'] ?? null)->toBe($fixtures->userId('writer'));
    $ids = ['mcp' => Json::int($mcp, 'id'), 'rest' => Json::int($rest->json(), 'id')];

    $reads = httpAttachmentReads($token, $ids['mcp']);
    expect($reads['mcp'])->toBe($reads['rest'])
        ->and($reads['mcp']['content'] ?? null)->toBe($input['link']);

    $query = ['filter' => ['uploaded_to' => $page], 'sort' => 'id'];
    $list = httpAttachmentData(httpAttachmentCall($token, 'bookstack_attachments_list', $query));
    $restList = $fixtures->nativeReadAs('writer', 'attachments?' . http_build_query($query));
    expect($list)->toBe($restList->json())
        ->and(array_column(Json::array($list, 'data'), 'id'))->toBe(array_values($ids));

    $change = ['name' => 'Renamed runbook ' . $suffix, 'link' => 'https://example.test/renamed?id=' . $suffix];
    $updated = httpAttachmentData(httpAttachmentCall($token, 'bookstack_attachments_update', ['id' => $ids['mcp']] + $change));
    $restUpdate = $fixtures->nativeAs('writer', 'PUT', 'attachments/' . $ids['rest'], $change);
    expect($restUpdate->status)->toBe(200)
        ->and(httpAttachmentFields($updated))->toBe(httpAttachmentFields($restUpdate->json()))
        ->and(httpAttachmentReads($token, $ids['mcp'])['mcp']['content'] ?? null)->toBe($change['link']);

    $deleted = httpAttachmentCall($token, 'bookstack_attachments_delete', ['id' => $ids['mcp']]);
    $restDelete = $fixtures->nativeAs('writer', 'DELETE', 'attachments/' . $ids['rest']);
    expect(Json::get($deleted, 'isError'))->toBeFalse()
        ->and(Json::get($deleted, 'content.0.text'))->toBe('Done.')
        ->and($restDelete->status)->toBe(204)
        ->and($fixtures->nativeReadAs('writer', 'attachments/' . $ids['mcp'])->status)->toBe(404)
        ->and(httpAttachmentRows($page))->toBe([]);
});

it('uploads, reads, replaces and deletes a file attachment with the same bytes as REST', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $page = httpAttachmentPage('File attachments ' . $suffix);
    $bytes = random_bytes(3000) . $suffix;
    $fields = ['uploaded_to' => $page, 'name' => 'Backup notes ' . $suffix];

    $mcp = httpAttachmentData(httpAttachmentCall($token, 'bookstack_attachments_create', $fields + [
        'file' => ['name' => 'notes.txt', 'content_base64' => base64_encode($bytes)],
    ]));
    $rest = $fixtures->nativeUploadAs('writer', 'attachments', $fields, 'notes.txt', $bytes);
    expect($rest->status)->toBe(200, $rest->body)
        ->and(httpAttachmentFields($mcp))->toBe(httpAttachmentFields($rest->json()))
        ->and($mcp['external'] ?? null)->toBeFalse()
        ->and($mcp['extension'] ?? null)->toBe('txt')
        ->and(httpTemporaryCopies($bytes))->toBe([]);
    $ids = ['mcp' => Json::int($mcp, 'id'), 'rest' => Json::int($rest->json(), 'id')];

    foreach ($ids as $id) {
        $reads = httpAttachmentReads($token, $id);
        expect($reads['mcp'])->toBe($reads['rest'])
            ->and(httpAttachmentHash($reads['mcp']))->toBe(hash('sha256', $bytes));
    }

    $replacement = random_bytes(5000);
    $updated = httpAttachmentData(httpAttachmentCall($token, 'bookstack_attachments_update', [
        'id' => $ids['mcp'],
        'name' => 'Replaced notes ' . $suffix,
        'file' => ['name' => 'notes.csv', 'content_base64' => base64_encode($replacement)],
    ]));
    $restUpdate = $fixtures->nativeUploadAs('writer', 'attachments/' . $ids['rest'], ['_method' => 'PUT', 'name' => 'Replaced notes ' . $suffix], 'notes.csv', $replacement);
    expect($restUpdate->status)->toBe(200, $restUpdate->body)
        ->and(httpAttachmentFields($updated))->toBe(httpAttachmentFields($restUpdate->json()))
        ->and($updated['extension'] ?? null)->toBe('csv')
        ->and(httpTemporaryCopies($replacement))->toBe([]);

    foreach ($ids as $id) {
        expect(httpAttachmentHash(httpAttachmentReads($token, $id)['mcp']))->toBe(hash('sha256', $replacement));
    }

    $stored = Json::string(httpAttachmentRows($page)[0], 'path');
    $deleted = httpAttachmentCall($token, 'bookstack_attachments_delete', ['id' => $ids['mcp']]);
    expect(Json::get($deleted, 'content.0.text'))->toBe('Done.')
        ->and($fixtures->nativeAs('writer', 'DELETE', 'attachments/' . $ids['rest'])->status)->toBe(204)
        ->and(httpAttachmentRows($page))->toBe([])
        ->and(file_exists($fixtures->instancePath() . '/storage/uploads/files/' . substr($stored, strlen('uploads/files/'))))->toBeFalse();
});

it('moves an attachment to another page only with the rights on both pages, as REST does', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $pages = [
        'source' => httpAttachmentPage('Move source ' . $suffix),
        'destination' => httpAttachmentPage('Move destination ' . $suffix),
        'hidden' => httpAttachmentPage('Move hidden ' . $suffix, true),
        'view only' => httpAttachmentPage('Move view only ' . $suffix),
        'locked source' => httpAttachmentPage('Move locked source ' . $suffix),
    ];
    $create = static function (int $page, string $name) use ($fixtures): int {
        $response = $fixtures->nativeApi('POST', 'attachments', ['uploaded_to' => $page, 'name' => $name, 'link' => 'https://example.test/' . $name]);
        expect($response->status)->toBe(200);

        return Json::int($response->json(), 'id');
    };
    $twins = static fn (int $page, string $name): array => ['mcp' => $create($page, 'mcp-' . $name), 'rest' => $create($page, 'rest-' . $name)];
    $attachments = ['allowed' => $twins($pages['source'], 'allowed-' . $suffix), 'refused' => $twins($pages['source'], 'refused-' . $suffix)];
    $locked = $twins($pages['locked source'], 'locked-' . $suffix);
    httpAttachmentViewOnly($pages['view only']);
    httpAttachmentViewOnly($pages['locked source']);

    $moved = httpAttachmentData(httpAttachmentCall($token, 'bookstack_attachments_update', ['id' => $attachments['allowed']['mcp'], 'uploaded_to' => $pages['destination']]));
    $restMove = $fixtures->nativeAs('writer', 'PUT', 'attachments/' . $attachments['allowed']['rest'], ['uploaded_to' => $pages['destination']]);
    expect($restMove->status)->toBe(200)
        ->and($moved['uploaded_to'] ?? null)->toBe($pages['destination'])
        ->and(httpAttachmentFields($moved))->toBe(array_merge(httpAttachmentFields($restMove->json()), ['name' => 'mcp-allowed-' . $suffix]));

    $cases = [
        'to a page that the account does not see' => [$attachments['refused'], $pages['hidden'], 404],
        'to a page that the account cannot update' => [$attachments['refused'], $pages['view only'], 403],
        'from a page that the account cannot update' => [$locked, $pages['destination'], 403],
    ];

    foreach ($cases as $case => [$twin, $destination, $status]) {
        $before = [Database::rows('attachments', ['id' => $twin['mcp']]), Database::rows('attachments', ['id' => $twin['rest']])];
        $mcp = httpAttachmentCall($token, 'bookstack_attachments_update', ['id' => $twin['mcp'], 'uploaded_to' => $destination, 'name' => 'Moved ' . $suffix]);
        $rest = $fixtures->nativeAs('writer', 'PUT', 'attachments/' . $twin['rest'], ['uploaded_to' => $destination, 'name' => 'Moved ' . $suffix]);

        expect($rest->status)->toBe($status, $case);
        expectAttachmentError($mcp, httpAttachmentRefusal($rest));
        expect([Database::rows('attachments', ['id' => $twin['mcp']]), Database::rows('attachments', ['id' => $twin['rest']])])->toBe($before, $case);
    }
});

it('refuses invalid base64, a file above a limit, and an unsafe link without creating anything', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $page = httpAttachmentPage('Refused attachments ' . $suffix);
    $base = ['uploaded_to' => $page, 'name' => 'Refused ' . $suffix];

    expectAttachmentError(
        httpAttachmentCall($token, 'bookstack_attachments_create', $base + ['file' => ['name' => 'a.txt', 'content_base64' => "QUJD\nQUJD"]]),
        'The file content is not valid base64.',
    );

    $tooLarge = random_bytes(HTTP_ATTACHMENT_LIMIT + 1);
    expectAttachmentError(
        httpAttachmentCall($token, 'bookstack_attachments_create', $base + ['file' => ['name' => 'large.bin', 'content_base64' => base64_encode($tooLarge)]]),
        'The file has 1048577 bytes. The limit is 1048576 bytes.',
    );

    // Within the module limit, above the upload limit of BookStack.
    $aboveUpload = random_bytes(HTTP_UPLOAD_LIMIT + 1000);
    $mcp = httpAttachmentCall($token, 'bookstack_attachments_create', $base + ['file' => ['name' => 'upload.bin', 'content_base64' => base64_encode($aboveUpload)]]);
    $rest = $fixtures->nativeUploadAs('writer', 'attachments', $base, 'upload.bin', $aboveUpload);
    expect($rest->status)->toBe(422, $rest->body)
        ->and(httpTemporaryCopies($aboveUpload))->toBe([]);
    expectAttachmentError($mcp, httpAttachmentRefusal($rest));

    foreach (['javascript:alert(1)', 'data:text/html,<script>alert(1)</script>'] as $link) {
        $mcp = httpAttachmentCall($token, 'bookstack_attachments_create', $base + ['link' => $link]);
        $rest = $fixtures->nativeAs('writer', 'POST', 'attachments', $base + ['link' => $link]);
        expect($rest->status)->toBe(422, $link);
        expectAttachmentError($mcp, httpAttachmentRefusal($rest));
    }

    expect(httpAttachmentRows($page))->toBe([]);
});

it('reads a file of exactly the limit and refuses a larger stored file with its size and the limit', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $page = httpAttachmentPage('Large attachment ' . $suffix);
    $created = $fixtures->nativeUploadAs('writer', 'attachments', ['uploaded_to' => $page, 'name' => 'Large ' . $suffix], 'large.bin', 'small');
    expect($created->status)->toBe(200);
    $id = Json::int($created->json(), 'id');
    // BookStack refuses an upload above 1,024,000 bytes, so the check writes the stored file itself.
    $stored = $fixtures->instancePath() . '/storage/uploads/files/' . substr(Json::string(httpAttachmentRows($page)[0], 'path'), strlen('uploads/files/'));

    $limit = random_bytes(HTTP_ATTACHMENT_LIMIT);
    file_put_contents($stored, $limit);
    $read = httpAttachmentReads($token, $id);
    expect($read['mcp'])->toBe($read['rest'])
        ->and(httpAttachmentHash($read['mcp']))->toBe(hash('sha256', $limit));

    file_put_contents($stored, $limit . 'x');
    expectAttachmentError(httpAttachmentCall($token, 'bookstack_attachments_read', ['id' => $id]), 'The file has 1048577 bytes. The limit is 1048576 bytes.');
    expect($fixtures->nativeReadAs('writer', 'attachments/' . $id)->status)->toBe(200);
});

it('refuses the attachments of a page that the account does not see, as REST does', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $page = httpAttachmentPage('Hidden attachment ' . $suffix, true);
    $created = $fixtures->nativeApi('POST', 'attachments', ['uploaded_to' => $page, 'name' => 'Hidden ' . $suffix, 'link' => 'https://example.test/hidden-' . $suffix]);
    expect($created->status)->toBe(200);
    $id = Json::int($created->json(), 'id');
    $before = httpAttachmentRows($page);

    foreach ([
        ['bookstack_attachments_read', 'GET', []],
        ['bookstack_attachments_update', 'PUT', ['name' => 'Changed ' . $suffix]],
        ['bookstack_attachments_delete', 'DELETE', []],
    ] as [$tool, $method, $change]) {
        $mcp = Mcp::callTool($token, $tool, ['id' => $id] + $change);
        $rest = $fixtures->nativeAs('writer', $method, 'attachments/' . $id, $change);
        expect($rest->status)->toBe(404, $tool)
            ->and($mcp->body)->not->toContain('Hidden ' . $suffix);
        expectAttachmentError(Mcp::result($mcp), httpAttachmentRefusal($rest));
    }

    $query = ['filter' => ['uploaded_to' => $page]];
    $list = httpAttachmentData(httpAttachmentCall($token, 'bookstack_attachments_list', $query));
    expect($list)->toBe($fixtures->nativeReadAs('writer', 'attachments?' . http_build_query($query))->json())
        ->and(Json::get($list, 'total'))->toBe(0)
        ->and(httpAttachmentRows($page))->toBe($before);
});

it('refuses attachment writes to an account without the attachment permissions, as REST does', function (): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('second', OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $page = $fixtures->pageId('shared');
    $created = $fixtures->nativeAs('writer', 'POST', 'attachments', ['uploaded_to' => $page, 'name' => 'Writer ' . $suffix, 'link' => 'https://example.test/writer-' . $suffix]);
    expect($created->status)->toBe(200);
    $id = Json::int($created->json(), 'id');
    $before = httpAttachmentRows($page);

    foreach ([
        ['bookstack_attachments_create', 'POST', 'attachments', ['uploaded_to' => $page, 'name' => 'Second ' . $suffix, 'link' => 'https://example.test/second']],
        ['bookstack_attachments_update', 'PUT', 'attachments/' . $id, ['name' => 'Second ' . $suffix]],
        ['bookstack_attachments_delete', 'DELETE', 'attachments/' . $id, []],
    ] as [$tool, $method, $path, $arguments]) {
        $mcp = httpAttachmentCall($token, $tool, ($method === 'POST' ? [] : ['id' => $id]) + $arguments);
        $rest = $fixtures->nativeAs('second', $method, $path, $arguments);
        expect($rest->status)->toBe(403, $tool);
        expectAttachmentError($mcp, httpAttachmentRefusal($rest));
    }

    expect(httpAttachmentRows($page))->toBe($before);
    expect($fixtures->nativeAs('writer', 'DELETE', 'attachments/' . $id)->status)->toBe(204);
});

it('refuses attachment writes with a read token before BookStack runs them', function (): void {
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $page = httpAttachmentPage('Read token ' . $suffix);
    $created = Fixtures::get()->nativeAs('writer', 'POST', 'attachments', ['uploaded_to' => $page, 'name' => 'Kept ' . $suffix, 'link' => 'https://example.test/kept']);
    $id = Json::int($created->json(), 'id');
    $before = httpAttachmentRows($page);

    foreach ([
        ['bookstack_attachments_create', ['uploaded_to' => $page, 'name' => 'Refused ' . $suffix, 'file' => ['name' => 'a.txt', 'content_base64' => base64_encode('refused')]]],
        ['bookstack_attachments_update', ['id' => $id, 'name' => 'Refused ' . $suffix]],
        ['bookstack_attachments_delete', ['id' => $id]],
    ] as [$tool, $arguments]) {
        $response = Mcp::callTool($token, $tool, $arguments);

        expect($response->status)->toBe(403, $tool)
            ->and($response->header('WWW-Authenticate'))->toContain('error="insufficient_scope"')->toContain('scope="mcp:read mcp:write"');
    }

    expect(httpAttachmentRows($page))->toBe($before)
        ->and(Json::get(httpAttachmentData(httpAttachmentCall($token, 'bookstack_attachments_read', ['id' => $id])), 'name'))->toBe('Kept ' . $suffix);
});
