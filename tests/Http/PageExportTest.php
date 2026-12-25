<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Browser;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\Script;

dataset('page export formats', [
    'html' => ['html'],
    'plaintext' => ['plaintext'],
    'markdown' => ['markdown'],
    'pdf' => ['pdf'],
    'zip' => ['zip'],
]);

dataset('page file export formats', [
    'pdf' => ['pdf'],
    'zip' => ['zip'],
]);

it('returns the native text export in a private tool result', function (string $format): void {
    $fixtures = Fixtures::get();
    $page = $fixtures->pageId('writer_only');
    $native = $fixtures->nativeReadAs('writer', "pages/$page/export/$format");

    expect($native->status)->toBe(200)
        ->and($native->header('Content-Type'))->toBe('application/octet-stream');

    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $mcp = Mcp::callTool($token, 'bookstack_pages_export_' . $format, ['id' => $page], Mcp::CODEX);
    $result = $mcp->json();
    expect($mcp->status)->toBe(200)
        ->and(Json::get($result, 'result.isError'))->toBeFalse()
        ->and($mcp->header('Cache-Control'))->toContain('private', 'no-store');

    $actual = Json::string($result, 'result.content.0.text');
    // BookStack assigns a fresh CSP nonce to each HTML response.
    $normalize = static fn (string $body): ?string => preg_replace('/(?<=&#039;nonce-)[A-Za-z0-9]+(?=&#039;)/', 'test', $body);

    expect($format === 'html' ? $normalize($actual) : $actual)
        ->toBe($format === 'html' ? $normalize($native->body) : $native->body);
})->with(['html', 'plaintext', 'markdown']);

/**
 * The absolute URL of the native web export of a page, built from its slugs.
 */
function exportPageUrl(int $page, string $format): string
{
    $fixtures = Fixtures::get();
    $read = $fixtures->nativeReadAs('writer', "pages/$page");
    $book = $fixtures->nativeReadAs('writer', 'books/' . Json::int($read->json(), 'book_id'));

    return sprintf(
        '%s/books/%s/page/%s/export/%s',
        $fixtures->baseUrl(),
        Json::string($book->json(), 'slug'),
        Json::string($read->json(), 'slug'),
        $format,
    );
}

it('returns a link to the native export of a PDF or ZIP file, in text only', function (string $format): void {
    $fixtures = Fixtures::get();
    $page = $fixtures->pageId('writer_only');
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $mcp = Mcp::callTool($token, 'bookstack_pages_export_' . $format, ['id' => $page], Mcp::CODEX);
    $result = $mcp->json();

    expect($mcp->status)->toBe(200)
        ->and($mcp->header('Cache-Control'))->toContain('private', 'no-store')
        ->and(Json::get($result, 'result.isError'))->toBeFalse()
        ->and(Json::get($result, 'result.structuredContent'))->toBeNull()
        ->and(Json::array($result, 'result.content'))->toHaveCount(1)
        ->and(Json::get($result, 'result.content.0.type'))->toBe('text')
        ->and($mcp->body)->not->toContain($token, 'base64');

    // The checks below use the link that the tool returns, not the expected one.
    $text = Json::string($result, 'result.content.0.text');
    expect(preg_match_all('~https?://\S+~', $text, $links))->toBe(1);
    $url = $links[0][0];

    expect($url)->toBe(exportPageUrl($page, $format))
        ->and(parse_url($url, PHP_URL_QUERY))->toBeNull()
        ->and(parse_url($url, PHP_URL_FRAGMENT))->toBeNull();

    expectPrivatePageDownload($fixtures, $page, $format, $url);
})->with('page file export formats');

/** @return array<array-key, mixed> */
function exportZipEntries(string $bytes, string $folder): array
{
    $file = tempnam($folder, 'export-');
    if ($file === false) {
        throw new RuntimeException('Cannot create an export test file.');
    }

    try {
        expect(file_put_contents($file, $bytes))->toBe(strlen($bytes));
        $data = json_decode(Script::run('inspect-export-zip.php', [$file]), true, flags: JSON_THROW_ON_ERROR);
        $data = is_array($data) ? $data : [];
        expect(Json::get($data, 'page.name'))->toBe('Writer only test page');

        // BookStack assigns a fresh export date, and ZIP entries have timestamps.
        unset($data['exported_at']);

        return $data;
    } finally {
        unlink($file);
    }
}

it('keeps the native refusal for a page hidden from an account that can export', function (string $format): void {
    $fixtures = Fixtures::get();
    $page = $fixtures->pageId('writer_only');
    $native = $fixtures->nativeReadAs('second', "pages/$page/export/$format");
    $token = OAuth::token('second', OAuth::READ)->accessToken;
    $mcp = Mcp::callTool($token, 'bookstack_pages_export_' . $format, ['id' => $page]);
    $result = $mcp->json();

    expect($native->status)->toBe(404)
        ->and(Json::get($result, 'result.isError'))->toBeTrue()
        ->and(Json::get($result, 'result.structuredContent'))->toBeNull()
        ->and(Json::array($result, 'result.content'))->toHaveCount(1)
        ->and(Json::string($result, 'result.content.0.text'))->toContain(Json::string($native->json(), 'error.message'))
        ->and($mcp->body)->not->toContain('Writer only test page', 'Visible to the HTTP Writer role only.', '/export/');
})->with('page export formats');

it('gives no link for a draft page, which has no native web export', function (string $format): void {
    $fixtures = Fixtures::get();
    $draft = (int) Script::run('new-draft.php', [
        $fixtures->instancePath(), 'create', (string) $fixtures->userId('writer'), (string) $fixtures->bookId(),
    ]);

    try {
        // The REST export accepts the draft of its owner.
        expect($fixtures->nativeReadAs('writer', "pages/$draft/export/$format")->status)->toBe(200);

        $token = OAuth::token('writer', OAuth::READ)->accessToken;
        $mcp = Mcp::callTool($token, 'bookstack_pages_export_' . $format, ['id' => $draft]);
        $result = $mcp->json();

        expect(Json::get($result, 'result.isError'))->toBeTrue()
            ->and(Json::get($result, 'result.structuredContent'))->toBeNull()
            ->and(Json::string($result, 'result.content.0.text'))->toBe('BookStack has no export link for this page.')
            ->and($mcp->body)->not->toContain('/export/', '/draft/');
    } finally {
        Script::run('new-draft.php', [$fixtures->instancePath(), 'destroy', (string) $draft]);
    }
})->with('page file export formats');

it('refuses an export when the account can see the page but has no export permission', function (): void {
    $fixtures = Fixtures::get();
    $page = $fixtures->pageId('shared');
    $native = $fixtures->nativeReadAs('reader', "pages/$page/export/zip");
    $token = OAuth::token('reader', OAuth::READ)->accessToken;
    $mcp = Mcp::callTool($token, 'bookstack_pages_export_zip', ['id' => $page]);
    $result = $mcp->json();

    expect($native->status)->toBe(403)
        ->and(Json::get($result, 'result.isError'))->toBeTrue()
        ->and(Json::get($result, 'result.structuredContent'))->toBeNull()
        ->and(Json::string($result, 'result.content.0.text'))->toContain('BookStack returned HTTP 403')
        ->and($mcp->body)->not->toContain('/export/');
});

it('enforces the export byte limit', function (string $format, int $extraBytes, bool $allowed): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $limit = 1048576;
    $name = 'Bounded export test page';
    $text = $format === 'zip'
        ? base64_encode(random_bytes($limit + 8192))
        : str_repeat('x', $limit - strlen($name) - 2 + $extraBytes);
    $page = $fixtures->nativeApi('POST', 'pages', [
        'book_id' => $fixtures->bookId(),
        'name' => $name,
        'html' => '<p>' . $text . '</p>',
    ]);
    expect($page->status)->toBe(200);
    $id = Json::int($page->json(), 'id');

    expectPageExportLimit($fixtures, $token, $id, $format, $allowed, $limit, $extraBytes);
})->with([
    'at the limit' => ['plaintext', 0, true],
    'one byte above the limit' => ['plaintext', 1, false],
    'ZIP above the limit' => ['zip', 0, true],
]);

function expectPrivatePageDownload(Fixtures $fixtures, int $page, string $format, string $url): void
{
    // The signed-in browser of an account that can export gets the file.
    $download = Browser::signedIn('writer')->get($url);
    $native = $fixtures->nativeReadAs('writer', "pages/$page/export/$format");
    $slug = Json::string($fixtures->nativeReadAs('writer', "pages/$page")->json(), 'slug');

    expect($download->status)->toBe(200)
        ->and($download->header('Content-Type'))->toBe('application/octet-stream')
        ->and($download->header('Content-Disposition'))->toBe("attachment; filename*=UTF-8''$slug.$format");

    if ($format === 'zip') {
        expect($download->body)->toStartWith("PK\x03\x04")
            ->and(exportZipEntries($download->body, $fixtures->runPath()))
            ->toBe(exportZipEntries($native->body, $fixtures->runPath()));
    } else {
        expect($download->body)->toStartWith('%PDF-')->toContain('startxref', '%%EOF')
            ->and(strlen($download->body))->toBe(strlen($native->body));
    }

    // Without a session, or for an account that cannot see the page, BookStack gives no file.
    foreach (['anonymous' => Browser::anonymous(), 'reader' => Browser::signedIn('reader')] as $account => $browser) {
        $refused = $browser->get($url);

        expect($refused->status)->not->toBe(200, $account)
            ->and($refused->body)->not->toStartWith('%PDF-')
            ->and($refused->body)->not->toStartWith("PK\x03\x04");
    }
}

function expectPageExportLimit(Fixtures $fixtures, string $token, int $id, string $format, bool $allowed, int $limit, int $extraBytes): void
{
    try {
        $native = $fixtures->nativeReadAs('writer', "pages/$id/export/$format");
        expect($native->status)->toBe(200);
        if ($format === 'zip') {
            expect(strlen($native->body))->toBeGreaterThan($limit);
        } else {
            expect(strlen($native->body))->toBe($limit + $extraBytes);
        }

        $mcp = Mcp::callTool($token, 'bookstack_pages_export_' . $format, ['id' => $id])->json();
        expect(Json::get($mcp, 'result.isError'))->toBe(!$allowed)
            ->and(Json::get($mcp, 'result.structuredContent'))->toBeNull();
        $text = Json::string($mcp, 'result.content.0.text');
        if ($format === 'zip') {
            expect($text)->toEndWith("\n" . exportPageUrl($id, $format));
        } else {
            expect($text)->toBe($allowed ? $native->body : 'The BookStack export exceeds 1048576 bytes.');
        }
    } finally {
        expect($fixtures->nativeApi('DELETE', "pages/$id")->status)->toBe(204);
    }
}
