<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Browser;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\HttpResponse;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\Script;

const CONTENT_EXPORT_FORMATS = ['html' => null, 'plaintext' => null, 'markdown' => null, 'pdf' => 'application/pdf', 'zip' => 'application/zip'];

/** The text of the page that the writer cannot see. No export of the writer may contain it. */
const CONTENT_EXPORT_HIDDEN = ['Hidden export test page', 'Hidden from the HTTP Writer role.'];

/**
 * The text that the writer sees in each export: the names and the text of the visible pages.
 * The book export also has the page at the root of the book.
 */
const CONTENT_EXPORT_VISIBLE = [
    'pages' => ['Writer only test page', 'Visible to the HTTP Writer role only.'],
    'chapters' => ['Export test chapter', 'Export chapter page', 'Chapter section', 'Visible text in the chapter.'],
    'books' => [
        'Export test book', 'Export test chapter', 'Export chapter page', 'Chapter section', 'Visible text in the chapter.',
        'Export book page', 'Book section', 'Visible text at the book root.',
    ],
];

/** The labels of the BookStack Export menu that the guide tells the reader to select. */
const CONTENT_EXPORT_MENU = ['pdf' => 'PDF File', 'zip' => 'Portable ZIP'];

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

    contentExportHidePage($fixtures, $hidden);

    return $GLOBALS['contentExportTree'] = ['books' => $book, 'chapters' => $chapter];
}

function contentExportHidePage(Fixtures $fixtures, int $hidden): void
{
    $none = ['view' => false, 'create' => false, 'update' => false, 'delete' => false];
    $permissions = $fixtures->nativeApi('PUT', 'content-permissions/page/' . $hidden, [
        'fallback_permissions' => ['inheriting' => false] + $none,
    ]);
    expect($permissions->status)->toBe(200, $permissions->body);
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
function contentExportPdfString(string $text): string
{
    return "\xFE\xFF" . implode('', array_map(static fn (string $char): string => "\0" . $char, str_split($text)));
}

function contentExportPdfFixture(?int $lengthAdjustment = 0): string
{
    $text = contentExportPdfString('PDF');
    // The comment makes the last byte of the zlib checksum 0x0D.
    $data = gzcompress("BT ($text) Tj ($text) Tj ET\n% " . str_repeat('a', 24) . "\n", 6);
    expect($data)->toBeString()->toEndWith("\x0D");
    $data = (string) $data;
    $length = $lengthAdjustment === null ? '' : ' /Length ' . (strlen($data) + $lengthAdjustment);

    $objects = [
        1 => '<< /Type /Catalog /Pages 2 0 R >>',
        2 => '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        3 => '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 100 100] /Contents 4 0 R >>',
        4 => "<< /Filter /FlateDecode$length >>\nstream\n$data\nendstream",
    ];
    $pdf = "%PDF-1.4\n";
    $rows = "0000000000 65535 f \n";
    foreach ($objects as $number => $object) {
        $rows .= sprintf("%010d 00000 n \n", strlen($pdf));
        $pdf .= "$number 0 obj\n$object\nendobj\n";
    }

    $xrefOffset = strlen($pdf);

    return $pdf . "xref\n0 5\n{$rows}trailer\n<< /Size 5 /Root 1 0 R >>\nstartxref\n$xrefOffset\n%%EOF\n";
}

it('reads all PDF text when a compressed stream ends with a carriage return', function (): void {
    expect(contentExportPdfText(contentExportPdfFixture()))->toBe("\u{FEFF}PDF\n\u{FEFF}PDF");
});

it('reports an invalid PDF content stream length', function (?int $lengthAdjustment, string $message): void {
    expect(fn (): string => contentExportPdfText(contentExportPdfFixture($lengthAdjustment)))->toThrow(RuntimeException::class, $message);
})->with([
    'missing length' => [null, 'PDF content stream is missing a direct /Length value.'],
    'length too short' => [-2, 'PDF content stream /Length does not match endstream.'],
    'length too long' => [1, 'PDF content stream /Length does not match endstream.'],
]);

/**
 * Checks the signature and the cross-reference table of a PDF file: each
 * offset in the table points to the start of its object.
 *
 * @return array<int, string> the objects in use, from "N 0 obj" to their "endobj", by object number
 */
function contentExportPdfObjects(string $bytes): array
{
    expect($bytes)->toStartWith('%PDF-1.');
    $end = contentExportMatch('/startxref\s+([0-9]+)\s+%%EOF\s*\z/', $bytes);
    $offset = (int) $end[1];
    $table = contentExportMatch('/\Axref\s+0\s+([0-9]+)\s+/', substr($bytes, $offset));
    $count = (int) $table[1];
    $rows = substr($bytes, $offset + strlen($table[0]), 20 * $count);
    expect(preg_match_all('/([0-9]{10}) ([0-9]{5}) ([fn])\s{1,2}/', $rows, $entries, PREG_SET_ORDER))->toBe($count);
    $objects = [];

    foreach ($entries as $number => [, $objectOffset, , $kind]) {
        if ($kind === 'n') {
            $start = (int) $objectOffset;
            $stop = strpos($bytes, 'endobj', $start);
            expect(substr($bytes, $start, strlen("$number 0 obj")))->toBe("$number 0 obj")
                ->and($stop)->toBeInt();
            $objects[$number] = substr($bytes, $start, (int) $stop - $start);
        }
    }

    return $objects;
}

/**
 * The text that a PDF file of dompdf shows: one line for each text operator
 * (Tj or TJ) of the page content streams, in the order of the page tree.
 * Dompdf writes the text in UTF-16BE. The line order is the drawing order,
 * not always the reading order.
 */
function contentExportPdfText(string $bytes): string
{
    $objects = contentExportPdfObjects($bytes);
    $catalog = array_values(array_filter($objects, static fn (string $object): bool => preg_match('/\/Type\s*\/Catalog\b/', $object) === 1));
    expect($catalog)->toHaveCount(1);
    $tree = $objects[(int) contentExportMatch('/\/Pages\s+([0-9]+) 0 R/', $catalog[0])[1]] ?? '';
    preg_match_all('/([0-9]+) 0 R/', contentExportMatch('/\/Kids\s*\[([0-9R\s]*)\]/', $tree)[1], $pages);
    $string = '\((?:\\\\.|[^\\\\)])*\)';
    $lines = [];

    foreach ($pages[1] as $page) {
        $contents = $objects[(int) contentExportMatch('/\/Contents\s+([0-9]+) 0 R/', $objects[(int) $page] ?? '')[1]] ?? '';
        $stream = contentExportMatch('/\A[0-9]+ 0 obj\s*<<(.*?)>>\s*stream\r?\n/s', $contents);
        $data = contentExportPdfStreamData($stream[1], substr($contents, strlen($stream[0])));
        $data = str_contains($stream[1], '/FlateDecode') ? gzuncompress($data) : $data;
        expect($data)->toBeString();
        preg_match_all("/\\[((?:$string|[^\\]])*)\\]\\s*TJ|($string)\\s*Tj/s", (string) $data, $shows, PREG_SET_ORDER);

        foreach ($shows as $show) {
            preg_match_all("/$string/s", ($show[2] ?? '') !== '' ? $show[2] : ($show[1] ?? ''), $strings);
            $lines[] = implode('', array_map(contentExportPdfDecode(...), $strings[0]));
        }
    }

    return implode("\n", $lines);
}

function contentExportPdfStreamData(string $dictionary, string $stream): string
{
    if (preg_match('/\/Length\s+([0-9]+)(?=\s*(?:\/|\z))/', $dictionary, $matches) !== 1) {
        throw new RuntimeException('PDF content stream is missing a direct /Length value.');
    }

    $length = (int) $matches[1];
    if (preg_match('/\A\r?\nendstream\s*\z/', substr($stream, $length)) !== 1) {
        throw new RuntimeException('PDF content stream /Length does not match endstream.');
    }

    return substr($stream, 0, $length);
}

/** Decodes a PDF literal string, "(...)" with its escapes, from UTF-16BE to UTF-8. */
function contentExportPdfDecode(string $literal): string
{
    $raw = (string) preg_replace_callback('/\\\\([0-7]{1,3}|.)/s', static fn (array $escape): string => match ($escape[1]) {
        'n' => "\n",
        'r' => "\r",
        't' => "\t",
        'b' => "\x08",
        'f' => "\x0C",
        default => preg_match('/\A[0-7]+\z/', $escape[1]) === 1 ? chr(octdec($escape[1]) & 0xFF) : $escape[1],
    }, substr($literal, 1, -1));
    $json = '"' . implode('', array_map(static fn (string $unit): string => '\u' . bin2hex(str_pad($unit, 2, "\0")), str_split($raw, 2))) . '"';
    $text = json_decode($json, flags: JSON_THROW_ON_ERROR);

    return is_string($text) ? $text : '';
}

/**
 * Checks the text of a page, chapter, or book PDF: the text of each page
 * that the writer sees, and no text of the page that the writer cannot see.
 */
function contentExportCheckPdfText(string $resource, string $bytes): void
{
    $text = contentExportPdfText($bytes);

    foreach (CONTENT_EXPORT_VISIBLE[$resource] as $visible) {
        expect($text)->toContain($visible);
    }

    foreach (CONTENT_EXPORT_HIDDEN as $hidden) {
        expect($text)->not->toContain($hidden);
    }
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

    expectBinaryContentExport($result, $native, $format, $fixtures, $resource, $id);
})->with('content exports');

it('links to PDF exports of a page and a book above the byte limit', function (): void {
    $fixtures = Fixtures::get();
    $book = $fixtures->nativeApi('POST', 'books', ['name' => 'Large PDF export test']);
    expect($book->status)->toBe(200);
    $bookId = Json::int($book->json(), 'id');

    try {
        // BookStack removes a base64 image above its upload limit from the page,
        // so the page has two images below this limit and a PDF above the module limit.
        $images = array_map(static fn (): string => largeExportImage(), range(1, 2));
        $page = $fixtures->nativeApi('POST', 'pages', [
            'book_id' => $bookId,
            'name' => 'Large PDF export page',
            'html' => implode('', array_map(static fn (string $image): string => '<img alt="Sample pixels" src="data:image/png;base64,' . base64_encode($image) . '">', $images)),
        ]);
        expect($page->status)->toBe(200)
            ->and(array_map(strlen(...), $images))->each->toBeLessThanOrEqual(1000000)
            ->and(substr_count(Json::string($page->json(), 'html'), '/uploads/images/gallery/'))->toBe(2);
        $bookPath = $fixtures->baseUrl() . '/books/' . Json::string($book->json(), 'slug');
        $pagePath = $bookPath . '/page/' . Json::string($page->json(), 'slug');
        expectLargePdfLink('pages', Json::int($page->json(), 'id'), $pagePath);
        expectLargePdfLink('books', $bookId, $bookPath);
    } finally {
        expect($fixtures->nativeApi('DELETE', "books/$bookId")->status)->toBe(204);
    }
});

function expectLargePdfLink(string $resource, int $id, string $path): void
{
    $file = Browser::signedIn('writer')->get($path . '/export/pdf');
    expect($file->status)->toBe(200)
        ->and($file->body)->toStartWith('%PDF-')
        ->and(strlen($file->body))->toBeGreaterThan(1048576);
    $result = contentExportCall('writer', "bookstack_{$resource}_export_pdf", ['id' => $id]);
    expect(Json::get($result, 'result.isError'))->toBeFalse()
        ->and(Json::get($result, 'result.structuredContent'))->toBeNull()
        ->and(Json::string($result, 'result.content.0.text'))->toEndWith("\n" . $path . '/export/pdf');
}

/**
 * A PNG of random RGB pixels. The image data stays large after compression,
 * but stays below the 1,000,000 bytes that BookStack keeps in a page with
 * FILE_UPLOAD_SIZE_LIMIT=1.
 */
function largeExportImage(): string
{
    $size = 570;
    $rows = array_map(static fn (): string => "\0" . random_bytes($size * 3), range(1, $size));
    $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));

    return "\x89PNG\r\n\x1a\n"
        . $chunk('IHDR', pack('NNCCCCC', $size, $size, 8, 2, 0, 0, 0))
        . $chunk('IDAT', (string) gzcompress(implode('', $rows)))
        . $chunk('IEND', '');
}

it('gives the PDF and ZIP files of a page, a chapter, and a book through the Export menu of BookStack, as the guide says', function (string $resource): void {
    $fixtures = Fixtures::get();
    expectExportGuideProcedure();

    $id = $resource === 'pages' ? $fixtures->pageId('writer_only') : contentExportTree()[$resource];
    $item = $fixtures->nativeReadAs('writer', "$resource/$id");
    expect($item->status)->toBe(200, $item->body);
    // A page read gives the book ID and no book slug.
    $path = match ($resource) {
        'books' => Json::string($item->json(), 'slug'),
        'chapters' => Json::string($item->json(), 'book_slug') . '/chapter/' . Json::string($item->json(), 'slug'),
        default => Json::string($fixtures->nativeReadAs('writer', 'books/' . Json::int($item->json(), 'book_id'))->json(), 'slug')
            . '/page/' . Json::string($item->json(), 'slug'),
    };

    // A new session of the writer, who can view the item and has Export content.
    Browser::forget('writer');
    $browser = Browser::signedIn('writer');
    $view = $browser->get($fixtures->baseUrl() . '/books/' . $path);
    expect($view->status)->toBe(200);
    $menu = contentExportMatch('/(<div[^>]*\bid="export-menu".*?<\/ul>)/s', $view->body)[1];
    expect($menu)->toContain('<span>Export</span>');

    expectNativeExportMenuLinks($browser, $menu, $resource, $fixtures, $id, $path);
})->with(['page' => ['pages'], 'chapter' => ['chapters'], 'book' => ['books']]);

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

/** @param array<array-key, mixed> $result */
function expectBinaryContentExport(array $result, HttpResponse $native, string $format, Fixtures $fixtures, string $resource, int $id): void
{
    $item = $fixtures->nativeReadAs('writer', "$resource/$id")->json();
    $slug = Json::string($item, 'slug');
    $path = $resource === 'books' ? $slug : Json::string($item, 'book_slug') . '/chapter/' . $slug;
    $link = $fixtures->baseUrl() . "/books/$path/export/$format";
    $text = Json::string($result, 'result.content.0.text');

    expect(Json::get($result, 'result.structuredContent'))->toBeNull()
        ->and(Json::array($result, 'result.content'))->toHaveCount(1)
        ->and($text)->toEndWith("\n" . $link)
        ->and($text)->not->toContain('base64');

    $url = substr($text, (int) strrpos($text, "\n") + 1);
    $download = Browser::signedIn('writer')->get($url);
    expect($download->status)->toBe(200)
        ->and($download->header('Content-Disposition'))->toStartWith('attachment;')->toEndWith('.' . $format)
        ->and(Browser::signedIn('reader')->get($url)->status)->toBe(302);

    expectBinaryExportContents($native, $download->body, $format, $fixtures, $resource, $id);
}

function expectBinaryExportContents(HttpResponse $native, string $bytes, string $format, Fixtures $fixtures, string $resource, int $id): void
{
    if ($format === 'pdf') {
        expect(count(contentExportPdfObjects($bytes)))->toBe(count(contentExportPdfObjects($native->body)))
            ->and(contentExportNormalize('pdf', $bytes))->toBe(contentExportNormalize('pdf', $native->body))
            ->and($bytes)->toContain('/Title (' . contentExportPdfString($resource === 'books' ? 'Export test book' : 'Export test chapter') . ')');
        // The same PDF from REST and MCP can still miss a visible page or show the hidden one.
        contentExportCheckPdfText($resource, $native->body);
        contentExportCheckPdfText($resource, $bytes);

        return;
    }

    $zip = contentExportZipData($bytes, $fixtures->runPath());
    expect($zip)->toBe(contentExportZipData($native->body, $fixtures->runPath()))
        ->and(Json::get($zip, ($resource === 'books' ? 'book' : 'chapter') . '.id'))->toBe($id)
        ->and(contentExportZipPages($resource, $zip))->toBe(contentExportPages($resource))
        ->and(contentExportJson($zip))->not->toContain(...CONTENT_EXPORT_HIDDEN);
}

function expectExportGuideProcedure(): void
{
    $guide = (string) file_get_contents(dirname(__DIR__, 2) . '/docs/guide/use.md');
    $procedure = contentExportMatch('/^## Export\n(.*?)(?=^## |\z)/ms', $guide)[1];
    expect($procedure)->toContain('**Export**', '**' . CONTENT_EXPORT_MENU['pdf'] . '**', '**' . CONTENT_EXPORT_MENU['zip'] . '**');
    expect($procedure)->not->toContain('```sh', 'python');
}

function expectNativeExportMenuLinks(Browser $browser, string $menu, string $resource, Fixtures $fixtures, int $id, string $path): void
{
    foreach (CONTENT_EXPORT_MENU as $format => $label) {
        $link = html_entity_decode(contentExportMatch('/<a href="([^"]+)"[^>]*><span>' . preg_quote($label, '/') . '<\/span>/', $menu)[1]);
        expect($link)->toBe($fixtures->baseUrl() . "/books/$path/export/$format");

        // The chapter and book tests already open these same native links.
        if ($resource !== 'pages') {
            continue;
        }

        $file = $browser->get($link);
        expect($file->status)->toBe(200, $link)
            ->and($file->header('Content-Disposition'))->toStartWith('attachment;')->toEndWith('.' . $format);

        if ($format === 'pdf') {
            contentExportCheckPdfText($resource, $file->body);
        } else {
            $native = $fixtures->nativeReadAs('writer', "$resource/$id/export/zip");
            expect(contentExportZipData($file->body, $fixtures->runPath()))->toBe(contentExportZipData($native->body, $fixtures->runPath()));
        }
    }
}
