<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

dataset('page export formats', [
    'html' => ['html', null],
    'plaintext' => ['plaintext', null],
    'markdown' => ['markdown', null],
    'pdf' => ['pdf', 'application/pdf'],
    'zip' => ['zip', 'application/zip'],
]);

it('returns the native page export in a private tool result', function (string $format, ?string $mime): void {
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

    if ($mime === null) {
        $actual = Json::string($result, 'result.content.0.text');
        // BookStack assigns a fresh CSP nonce to each HTML response.
        $normalize = static fn (string $body): ?string => preg_replace("/'nonce-[A-Za-z0-9+\\/=_-]+'/", "'nonce-test'", $body);

        expect($format === 'html' ? $normalize($actual) : $actual)
            ->toBe($format === 'html' ? $normalize($native->body) : $native->body);

        return;
    }

    $data = Json::array($result, 'result.structuredContent');
    $bytes = base64_decode(Json::string($data, 'base64'), true);
    expect($bytes)->toBeString()
        ->and($data['mimeType'] ?? null)->toBe($mime)
        ->and($data['size'] ?? null)->toBe(strlen((string) $bytes))
        ->and($data['sha256'] ?? null)->toBe(hash('sha256', (string) $bytes));

    if ($format === 'zip') {
        expect(exportZipEntries((string) $bytes, $fixtures->runPath()))
            ->toBe(exportZipEntries($native->body, $fixtures->runPath()));
    } else {
        expect((string) $bytes)->toStartWith('%PDF-')->toContain('startxref', '%%EOF');
        expect($native->body)->toStartWith('%PDF-')->toContain('startxref', '%%EOF');
    }
})->with('page export formats');

/** @return array<string, mixed> */
function exportZipEntries(string $bytes, string $folder): array
{
    $file = tempnam($folder, 'export-');
    if ($file === false) {
        throw new RuntimeException('Cannot create an export test file.');
    }

    $zip = new ZipArchive();
    try {
        expect(file_put_contents($file, $bytes))->toBe(strlen($bytes));
        expect($zip->open($file, ZipArchive::CHECKCONS))->toBeTrue();
        try {
            expect($zip->numFiles)->toBe(2)
                ->and($zip->locateName('files/'))->not->toBeFalse();
            $data = json_decode((string) $zip->getFromName('data.json'), true, flags: JSON_THROW_ON_ERROR);
            $metadata = is_array($data) ? Json::array($data, 'page') : [];
            expect($metadata['name'] ?? null)->toBe('Writer only test page');

            // Compare the page entry. ZIP timestamps and exported_at depend on the clock.
            return $metadata;
        } finally {
            $zip->close();
        }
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
        ->and($mcp->body)->not->toContain('Writer only test page', 'Visible to the HTTP Writer role only.');
})->with('page export formats');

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
        ->and(Json::string($result, 'result.content.0.text'))->toContain('BookStack returned HTTP 403');
});

it('enforces the export byte limit', function (string $format, int $extraBytes, bool $allowed): void {
    $fixtures = Fixtures::get();
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $limit = 262144;
    $name = 'Bounded export test page';
    $text = $format === 'zip'
        ? base64_encode(random_bytes($limit + $extraBytes))
        : str_repeat('x', $limit - strlen($name) - 2 + $extraBytes);
    $page = $fixtures->nativeApi('POST', 'pages', [
        'book_id' => $fixtures->bookId(),
        'name' => $name,
        'html' => '<p>' . $text . '</p>',
    ]);
    expect($page->status)->toBe(200);
    $id = Json::int($page->json(), 'id');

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
            ->and(Json::get($mcp, 'result.structuredContent'))->toBeNull()
            ->and(Json::get($mcp, 'result.content.0.text'))
            ->toBe($allowed ? $native->body : 'The BookStack export exceeds 262144 bytes.');
    } finally {
        expect($fixtures->nativeApi('DELETE', "pages/$id")->status)->toBe(204);
    }
})->with([
    'at the limit' => ['plaintext', 0, true],
    'one byte above the limit' => ['plaintext', 1, false],
    'ZIP above the limit' => ['zip', 8192, false],
]);
