<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\Script;

const CONTENT_EXPORT_FORMATS = ['html' => null, 'plaintext' => null, 'markdown' => null, 'pdf' => 'application/pdf', 'zip' => 'application/zip'];

/** The text of the page that the writer cannot see. No export of the writer may contain it. */
const CONTENT_EXPORT_HIDDEN = ['Hidden export test page', 'Hidden from the HTTP Writer role.'];

dataset('content exports', function (): iterable {
    foreach (['chapters', 'books'] as $resource) {
        foreach (CONTENT_EXPORT_FORMATS as $format => $mime) {
            yield $resource . ' as ' . $format => [$resource, $format, $mime];
        }
    }
});

dataset('content resources', ['chapters' => ['chapters'], 'books' => ['books']]);

/**
 * A book with a page at its root and a chapter. The chapter has a page that
 * the writer sees and a page that only the admin sees. The admin creates the
 * tree once, then the end of this file sends it to the recycle bin.
 *
 * @return array{books: int, chapters: int}
 */
function contentExportTree(): array
{
    $tree = $GLOBALS['contentExportTree'] ?? null;

    if (is_array($tree)) {
        /** @var array{books: int, chapters: int} $tree */
        return $tree;
    }

    $fixtures = Fixtures::get();
    $create = static function (string $path, array $payload) use ($fixtures): int {
        $response = $fixtures->nativeApi('POST', $path, $payload);
        expect($response->status)->toBe(200, $response->body);

        return Json::int($response->json(), 'id');
    };

    $book = $create('books', ['name' => 'Export test book', 'description' => 'Book of the export checks.']);
    $chapter = $create('chapters', ['book_id' => $book, 'name' => 'Export test chapter', 'description' => 'Chapter of the export checks.']);
    $create('pages', ['chapter_id' => $chapter, 'name' => 'Export chapter page', 'html' => '<h2>Chapter section</h2><p>Visible text in the chapter.</p>']);
    $hidden = $create('pages', ['chapter_id' => $chapter, 'name' => CONTENT_EXPORT_HIDDEN[0], 'html' => '<p>' . CONTENT_EXPORT_HIDDEN[1] . '</p>']);
    $create('pages', ['book_id' => $book, 'name' => 'Export book page', 'markdown' => "# Book section\n\nVisible text at the book root."]);

    $none = ['view' => false, 'create' => false, 'update' => false, 'delete' => false];
    $permissions = $fixtures->nativeApi('PUT', 'content-permissions/page/' . $hidden, [
        'fallback_permissions' => ['inheriting' => false] + $none,
    ]);
    expect($permissions->status)->toBe(200, $permissions->body);

    return $GLOBALS['contentExportTree'] = ['books' => $book, 'chapters' => $chapter];
}

/**
 * The names of the pages that each export must contain, in BookStack order.
 *
 * @return list<string>
 */
function contentExportPages(string $resource): array
{
    return $resource === 'books' ? ['Export chapter page', 'Export book page'] : ['Export chapter page'];
}

/**
 * Replaces the values that BookStack makes new for each export.
 * HTML: the CSP nonce. PDF: the creation and change dates, and the file ID.
 */
function contentExportNormalize(string $format, string $body): string
{
    return (string) match ($format) {
        'html' => preg_replace('/(?<=&#039;nonce-)[A-Za-z0-9]+(?=&#039;)/', 'test', $body),
        'pdf' => preg_replace(
            ['/(?<=\/CreationDate \(D:)[0-9+\-\']+(?=\))/', '/(?<=\/ModDate \(D:)[0-9+\-\']+(?=\))/', '/(?<=\/ID\[)<[0-9a-f]{32}><[0-9a-f]{32}>(?=\])/'],
            ['00000000000000', '00000000000000', '<0><0>'],
            $body,
        ),
        default => $body,
    };
}

/** A PDF text string of dompdf: UTF-16BE with a byte order mark. The text must be ASCII. */
function contentExportPdfText(string $text): string
{
    return "\xFE\xFF" . implode('', array_map(static fn (string $char): string => "\0" . $char, str_split($text)));
}

/**
 * Checks the signature and the cross-reference table of a PDF file: each
 * offset in the table points to the start of its object.
 *
 * @return int the number of objects in the file
 */
function contentExportCheckPdf(string $bytes): int
{
    expect($bytes)->toStartWith('%PDF-1.');
    $end = contentExportMatch('/startxref\s+([0-9]+)\s+%%EOF\s*\z/', $bytes);
    $offset = (int) $end[1];
    $table = contentExportMatch('/\Axref\s+0\s+([0-9]+)\s+/', substr($bytes, $offset));
    $count = (int) $table[1];
    $rows = substr($bytes, $offset + strlen($table[0]), 20 * $count);
    expect(preg_match_all('/([0-9]{10}) ([0-9]{5}) ([fn])\s{1,2}/', $rows, $entries, PREG_SET_ORDER))->toBe($count);

    foreach ($entries as $number => [, $objectOffset, , $kind]) {
        if ($kind === 'n') {
            expect(substr($bytes, (int) $objectOffset, strlen("$number 0 obj")))->toBe("$number 0 obj");
        }
    }

    return $count;
}

/**
 * The matches of a pattern that must match.
 *
 * @return array{0: string, 1: string}
 */
function contentExportMatch(string $pattern, string $subject): array
{
    if (preg_match($pattern, $subject, $matches) !== 1 || !isset($matches[1])) {
        throw new RuntimeException('No match for ' . $pattern);
    }

    return [$matches[0], $matches[1]];
}

/**
 * Opens an export ZIP with the ZIP extension of the BookStack host and gives
 * its data.json, without the export date.
 *
 * @return array<array-key, mixed>
 */
function contentExportZipData(string $bytes, string $folder): array
{
    $file = tempnam($folder, 'export-');
    if ($file === false) {
        throw new RuntimeException('Cannot create an export test file.');
    }

    try {
        expect(file_put_contents($file, $bytes))->toBe(strlen($bytes));
        $data = json_decode(Script::run('inspect-export-zip.php', [$file]), true, flags: JSON_THROW_ON_ERROR);
        $data = is_array($data) ? $data : [];
        expect(Json::get($data, 'exported_at'))->toBeString();
        unset($data['exported_at']);

        return $data;
    } finally {
        unlink($file);
    }
}

/**
 * The names of the pages in the data.json of a chapter or book export.
 *
 * @param array<array-key, mixed> $data
 * @return list<string>
 */
function contentExportZipPages(string $resource, array $data): array
{
    if ($resource === 'chapters') {
        return array_values(array_map(static fn (mixed $page): string => Json::string((array) $page, 'name'), Json::array($data, 'chapter.pages')));
    }

    $names = [];
    foreach (Json::array($data, 'book.chapters') as $chapter) {
        foreach (Json::array((array) $chapter, 'pages') as $page) {
            $names[] = Json::string((array) $page, 'name');
        }
    }
    foreach (Json::array($data, 'book.pages') as $page) {
        $names[] = Json::string((array) $page, 'name');
    }

    return $names;
}

/**
 * @param array<string, mixed> $arguments
 * @return array<array-key, mixed>
 */
function contentExportCall(string $account, string $tool, array $arguments): array
{
    $response = Mcp::callTool(OAuth::token($account, OAuth::READ)->accessToken, $tool, $arguments, Mcp::CODEX);
    expect($response->status)->toBe(200, $tool . ': ' . $response->body)
        ->and(Json::get($response->json(), 'error'))->toBeNull()
        ->and($response->header('Cache-Control'))->toContain('private', 'no-store');

    return $response->json();
}

/**
 * Checks a refused export: the native status and error message, with no data and no detail of the content.
 * BookStack gives an error object for a missing item, and an error string for a missing permission.
 *
 * @param array<array-key, mixed> $mcp
 */
function contentExportRefused(array $mcp, HttpResponse $native, int $status): void
{
    $error = Json::get($native->json(), 'error');
    $message = is_array($error) ? Json::string($error, 'message') : $error;

    if (!is_string($message) || $message === '') {
        throw new RuntimeException('No BookStack error message in ' . $native->body);
    }

    expect($native->status)->toBe($status)
        ->and(Json::get($mcp, 'result.isError'))->toBeTrue()
        ->and(Json::get($mcp, 'result.structuredContent'))->toBeNull()
        ->and(Json::array($mcp, 'result.content'))->toHaveCount(1)
        ->and(Json::string($mcp, 'result.content.0.text'))
        ->toStartWith(sprintf('BookStack returned HTTP %d: ', $status))
        ->toContain($message);
}

/** @param array<array-key, mixed> $data */
function contentExportJson(array $data): string
{
    return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

it('returns the native chapter or book export in a private tool result', function (string $resource, string $format, ?string $mime): void {
    $fixtures = Fixtures::get();
    $id = contentExportTree()[$resource];
    $native = $fixtures->nativeReadAs('writer', "$resource/$id/export/$format");
    $result = contentExportCall('writer', "bookstack_{$resource}_export_$format", ['id' => $id]);

    expect($native->status)->toBe(200)
        ->and($native->header('Content-Type'))->toBe('application/octet-stream')
        ->and(Json::get($result, 'result.isError'))->toBeFalse()
        ->and($native->body)->not->toContain(...CONTENT_EXPORT_HIDDEN);

    if ($mime === null) {
        $actual = Json::string($result, 'result.content.0.text');
        expect(Json::array($result, 'result.content'))->toHaveCount(1)
            ->and(Json::get($result, 'result.structuredContent'))->toBeNull()
            ->and(contentExportNormalize($format, $actual))->toBe(contentExportNormalize($format, $native->body))
            ->and($actual)->toContain(...contentExportPages($resource))
            ->and($actual)->not->toContain(...CONTENT_EXPORT_HIDDEN);

        return;
    }

    $data = Json::array($result, 'result.structuredContent');
    $bytes = base64_decode(Json::string($data, 'base64'), true);
    expect(array_keys($data))->toBe(['mimeType', 'size', 'sha256', 'base64'])
        ->and($bytes)->toBeString()
        ->and($data['mimeType'] ?? null)->toBe($mime)
        ->and($data['size'] ?? null)->toBe(strlen((string) $bytes))
        ->and($data['sha256'] ?? null)->toBe(hash('sha256', (string) $bytes));
    $bytes = (string) $bytes;

    if ($format === 'pdf') {
        expect(contentExportCheckPdf($bytes))->toBe(contentExportCheckPdf($native->body))
            ->and(contentExportNormalize('pdf', $bytes))->toBe(contentExportNormalize('pdf', $native->body))
            ->and($bytes)->toContain('/Title (' . contentExportPdfText($resource === 'books' ? 'Export test book' : 'Export test chapter') . ')');

        return;
    }

    $zip = contentExportZipData($bytes, $fixtures->runPath());
    expect($zip)->toBe(contentExportZipData($native->body, $fixtures->runPath()))
        ->and(Json::get($zip, ($resource === 'books' ? 'book' : 'chapter') . '.id'))->toBe($id)
        ->and(contentExportZipPages($resource, $zip))->toBe(contentExportPages($resource))
        ->and(contentExportJson($zip))->not->toContain(...CONTENT_EXPORT_HIDDEN);
})->with('content exports');

it('saves the PDF and ZIP exports of a chapter and a book with the command of the guide', function (string $resource): void {
    $fixtures = Fixtures::get();
    $id = contentExportTree()[$resource];
    $guide = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/guide/pages.md');
    $command = contentExportMatch('/^## Retrieve an export\n.*?^```sh\n(.*?)^```$/ms', $guide)[1];

    foreach (['pdf' => '.pdf', 'zip' => '.zip'] as $format => $suffix) {
        $result = contentExportCall('writer', "bookstack_{$resource}_export_$format", ['id' => $id]);
        $native = $fixtures->nativeReadAs('writer', "$resource/$id/export/$format");
        $folder = $fixtures->runPath() . '/guide-' . bin2hex(random_bytes(6));
        expect(mkdir($folder, 0700))->toBeTrue();

        try {
            file_put_contents($folder . '/export.json', contentExportJson(Json::array($result, 'result.structuredContent')));
            $process = proc_open(['bash', '-c', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $folder);
            if ($process === false) {
                throw new RuntimeException('Cannot run the command of the guide.');
            }
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            $exit = proc_close($process);
            $saved = (string) file_get_contents($folder . '/export' . $suffix);

            expect([$exit, trim($output)])->toBe([0, 'Saved export' . $suffix])
                ->and(hash('sha256', $saved))->toBe(Json::string($result, 'result.structuredContent.sha256'));

            if ($format === 'pdf') {
                expect(contentExportNormalize('pdf', $saved))->toBe(contentExportNormalize('pdf', $native->body));
            } else {
                expect(contentExportZipData($saved, $folder))->toBe(contentExportZipData($native->body, $folder));
            }
        } finally {
            foreach (['export.json', 'export' . $suffix] as $file) {
                if (is_file($folder . '/' . $file)) {
                    unlink($folder . '/' . $file);
                }
            }
            rmdir($folder);
        }
    }
})->with('content resources');

it('refuses the export of a missing chapter or book and of one that the account cannot see, with the same answer', function (string $resource, string $format): void {
    $fixtures = Fixtures::get();
    $hidden = $fixtures->hiddenParentId($resource === 'books' ? 'book' : 'chapter');
    $missing = 2147483000;
    $tool = "bookstack_{$resource}_export_$format";
    $answers = [];

    foreach ([$hidden, $missing] as $id) {
        $native = $fixtures->nativeReadAs('writer', "$resource/$id/export/$format");
        $mcp = contentExportCall('writer', $tool, ['id' => $id]);
        contentExportRefused($mcp, $native, 404);
        expect(contentExportJson($mcp))->not->toContain('HTTP Checks Hidden');
        $answers[] = Json::string($mcp, 'result.content.0.text');
    }

    expect($answers[0])->toBe($answers[1]);
})->with('content resources')->with(array_keys(CONTENT_EXPORT_FORMATS));

it('refuses a chapter or book export when the account can see it but has no export permission', function (string $resource, string $format): void {
    $fixtures = Fixtures::get();
    $id = contentExportTree()[$resource];
    expect($fixtures->nativeReadAs('reader', "$resource/$id")->status)->toBe(200);

    $native = $fixtures->nativeReadAs('reader', "$resource/$id/export/$format");
    $mcp = contentExportCall('reader', "bookstack_{$resource}_export_$format", ['id' => $id]);
    contentExportRefused($mcp, $native, 403);
    expect(contentExportJson($mcp))->not->toContain('Export test', 'Visible text');
})->with('content resources')->with(array_keys(CONTENT_EXPORT_FORMATS));

it('refuses chapter and book export arguments outside the closed schema', function (string $resource): void {
    $id = contentExportTree()[$resource];
    $cases = [
        [['id' => (string) $id], 'The "id" argument must be of type integer.'],
        [['id' => $id, 'format' => 'pdf'], 'The tool has no "format" argument.'],
        [[], 'The "id" argument is required.'],
    ];

    foreach ($cases as [$arguments, $message]) {
        $mcp = contentExportCall('writer', "bookstack_{$resource}_export_pdf", $arguments);
        expect(Json::get($mcp, 'result.isError'))->toBeTrue()
            ->and(Json::get($mcp, 'result.content.0.text'))->toBe($message)
            ->and(Json::get($mcp, 'result.structuredContent'))->toBeNull();
    }
})->with('content resources');

afterAll(function (): void {
    $tree = $GLOBALS['contentExportTree'] ?? null;

    if (is_array($tree)) {
        expect(Fixtures::get()->nativeApi('DELETE', 'books/' . Json::int($tree, 'books'))->status)->toBe(204);
        unset($GLOBALS['contentExportTree']);
    }
});
