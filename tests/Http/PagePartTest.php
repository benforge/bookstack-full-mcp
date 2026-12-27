<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/** @return array<array-key, mixed> */
function httpSectionPage(string $format): array
{
    $fixtures = Fixtures::get();
    $body = $format === 'markdown'
        ? "Before {{@999999}}\n\n## **Setup**\n\nOld text\n\n### Detail\n\nMore\n\n## End\n\nAfter"
        : '<p>Before {{@999999}}</p><h2><strong>Setup</strong></h2><p>Old text</p><h3>Detail</h3><p>More</p><h2>End</h2><p>After</p>';
    $created = $fixtures->nativeApi('POST', 'pages', [
        'book_id' => $fixtures->bookId(),
        'name' => 'Parts ' . bin2hex(random_bytes(6)),
        $format => $body,
    ]);

    return $fixtures->nativeReadAs('writer', 'pages/' . Json::int($created->json(), 'id'))->json();
}

it('returns only headings and reads a section by block or title', function (string $format): void {
    $page = httpSectionPage($format);
    $token = OAuth::token('writer', OAuth::READ)->accessToken;
    $args = ['id' => Json::int($page, 'id')];
    $response = Mcp::callTool($token, 'bookstack_pages_outline', $args);
    $outline = Json::array(Mcp::result($response), 'structuredContent');
    $block = Json::string($outline, 'headings.0.id');
    expect($response->body)->not->toContain('Old text', 'Before', 'After')
        ->and($block)->toStartWith('bkmrk-')
        ->and(Json::string($page, 'raw_html'))->toContain('id="' . $block . '"')
        ->and(array_column(Json::array($outline, 'headings'), 'title'))->toBe(['Setup', 'Detail', 'End'])
        ->and(Json::int($outline, 'revision_count'))->toBe(Json::int($page, 'revision_count'));

    foreach ([$block, 'Setup'] as $section) {
        $read = Mcp::callTool($token, 'bookstack_pages_read_section', $args + ['section' => $section]);
        expect(Json::string(Mcp::result($read), 'structuredContent.content'))->toContain('Old text', 'More')
            ->and($read->body)->not->toContain('Before', 'After');
    }
})->with(['html', 'markdown']);
