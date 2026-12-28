<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;
use BookStackFullMcp\Tests\Http\Support\Png;

/*
 * The images in base64 in the HTML or the Markdown of a page. BookStack moves
 * each image to the gallery of the page when the account can create images,
 * and removes it from the content otherwise. Each MCP write has a twin write
 * through REST, with the native token of the same account. The checks compare
 * the saved content, the gallery image rows and the SHA-256 of the stored
 * image files.
 */

/** FILE_UPLOAD_SIZE_LIMIT=1 of the test instance: BookStack keeps an image of 1,000,000 bytes in a page. */
const HTTP_EMBEDDED_LIMIT = 1000000;

/**
 * The content of a page with one image in base64.
 */
function httpEmbeddedContent(string $format, string $text, string $bytes): string
{
    $uri = 'data:image/png;base64,' . base64_encode($bytes);

    return $format === 'html'
        ? '<p>' . $text . '</p><p><img src="' . $uri . '" alt="Diagram"></p>'
        : $text . "\n\n![Diagram](" . $uri . ')';
}

/**
 * The saved content of a page, read through REST as the account. The URL of
 * each gallery image becomes IMAGE: the image names are random.
 *
 * @return array<string, mixed>
 */
function httpEmbeddedPage(string $account, int $id): array
{
    $response = Fixtures::get()->nativeReadAs($account, 'pages/' . $id);
    expect($response->status)->toBe(200);
    $page = array_intersect_key($response->json(), array_flip(['html', 'raw_html', 'markdown', 'editor', 'revision_count', 'book_id']));

    return array_map(static fn (mixed $value): mixed => is_string($value)
        ? preg_replace('#https?://[^\s"\')]+/uploads/images/gallery/\d{4}-\d{2}/embedded-image-[A-Za-z0-9]{8}\.png#', 'IMAGE', $value)
        : $value, $page);
}

/**
 * The gallery image rows of a page, in the order of their IDs.
 *
 * @return list<array<string, mixed>>
 */
function httpEmbeddedRows(int $page): array
{
    $rows = Database::rows('images', ['type' => 'gallery', 'uploaded_to' => $page]);
    usort($rows, static fn (array $a, array $b): int => $a['id'] <=> $b['id']);

    return $rows;
}

/**
 * Writes a page through MCP and its twin through REST, as the account, and
 * compares the saved content.
 *
 * @param array{mcp: int, rest: int}|null $ids the twins to update, or null to create them
 * @param array<string, int|string> $content
 *
 * @return array{mcp: int, rest: int}
 */
function httpEmbeddedTwins(string $account, ?array $ids, array $content): array
{
    $fixtures = Fixtures::get();
    $token = OAuth::token($account, OAuth::WRITE)->accessToken;
    $suffix = bin2hex(random_bytes(4));
    $create = ['book_id' => $fixtures->bookId()];
    $mcp = Mcp::result($ids === null
        ? Mcp::callTool($token, 'bookstack_pages_create', $create + ['name' => 'MCP image ' . $suffix] + $content)
        : Mcp::callTool($token, 'bookstack_pages_update', ['id' => $ids['mcp']] + $content));
    $rest = $ids === null
        ? $fixtures->nativeAs($account, 'POST', 'pages', $create + ['name' => 'REST image ' . $suffix] + $content)
        : $fixtures->nativeAs($account, 'PUT', 'pages/' . $ids['rest'], $content);
    expect(Json::get($mcp, 'isError'))->toBeFalse(Json::encode($mcp))
        ->and($rest->status)->toBe(200, $rest->body);
    $ids ??= ['mcp' => Json::int($mcp, 'structuredContent.id'), 'rest' => Json::int($rest->json(), 'id')];

    expect(httpEmbeddedPage($account, $ids['mcp']))->toBe(httpEmbeddedPage($account, $ids['rest']))
        ->and(Json::string(httpEmbeddedPage($account, $ids['mcp']), 'html'))->not->toContain('data:image');

    return $ids;
}

/**
 * Checks that each twin has these gallery images, and that its content
 * shows the last one when the last write kept its image.
 *
 * @param array{mcp: int, rest: int} $ids
 * @param list<string> $images
 */
function expectEmbeddedImages(array $ids, array $images, bool $shown = true): void
{
    $fixtures = Fixtures::get();

    foreach ($ids as $id) {
        $rows = httpEmbeddedRows($id);
        $hashes = array_map(static fn (array $row): string|false => hash_file('sha256', $fixtures->instancePath() . '/public' . Json::string($row, 'path')), $rows);
        expect($hashes)->toBe(array_map(static fn (string $bytes): string => hash('sha256', $bytes), $images))
            ->and(array_column($rows, 'created_by'))->toBe(array_fill(0, count($images), $fixtures->userId('writer')));

        if ($shown) {
            $last = $rows[count($rows) - 1];
            expect(Json::get($fixtures->nativeReadAs('writer', 'pages/' . $id)->json(), 'html'))->toContain(Json::string($last, 'url'));
        }
    }
}

it('moves an image in base64 of a page to the gallery of the page, as REST does for an account with the image right', function (string $format): void {
    $first = Png::random();
    $ids = httpEmbeddedTwins('writer', null, [$format => httpEmbeddedContent($format, 'Created diagram', $first)]);
    expectEmbeddedImages($ids, [$first]);

    $second = Png::random();
    httpEmbeddedTwins('writer', $ids, [$format => httpEmbeddedContent($format, 'Updated diagram', $second)]);
    expectEmbeddedImages($ids, [$first, $second]);

    // BookStack removes an image above its upload limit from the content, without an error.
    httpEmbeddedTwins('writer', $ids, [$format => httpEmbeddedContent($format, 'Large diagram', Png::ofSize(HTTP_EMBEDDED_LIMIT + 1))]);
    expectEmbeddedImages($ids, [$first, $second], shown: false);
    $html = Json::string(httpEmbeddedPage('writer', $ids['mcp']), 'html');
    expect($html)->toContain('Large diagram')
        ->and($html)->not->toContain('IMAGE');
})->with(['html', 'markdown']);

it('removes an image in base64 from a page, as REST does for an account without the image right', function (string $format): void {
    $ids = httpEmbeddedTwins('second', null, [$format => httpEmbeddedContent($format, 'Created diagram', Png::random())]);
    httpEmbeddedTwins('second', $ids, [$format => httpEmbeddedContent($format, 'Updated diagram', Png::random())]);

    foreach ($ids as $id) {
        $html = Json::string(httpEmbeddedPage('second', $id), 'html');
        expect(httpEmbeddedRows($id))->toBe([])
            ->and($html)->toContain('Updated diagram')
            ->and($html)->not->toContain('IMAGE');
    }
})->with(['html', 'markdown']);
