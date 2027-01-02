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
    expect($response->body)->not->toContain('Old text');
    expect($response->body)->not->toContain('Before');
    expect($response->body)->not->toContain('After');
    expect($block)->toStartWith('bkmrk-')
        ->and(Json::string($page, 'raw_html'))->toContain('id="' . $block . '"')
        ->and(array_column(Json::array($outline, 'headings'), 'title'))->toBe(['Setup', 'Detail', 'End'])
        ->and(Json::int($outline, 'revision_count'))->toBe(Json::int($page, 'revision_count'));

    foreach ([$block, 'Setup'] as $section) {
        $read = Mcp::callTool($token, 'bookstack_pages_read_section', $args + ['section' => $section]);
        expect(Json::string(Mcp::result($read), 'structuredContent.content'))->toContain('Old text', 'More');
        expect($read->body)->not->toContain('Before');
        expect($read->body)->not->toContain('After');
    }
})->with(['html', 'markdown']);

/** @return array<string, array<string, string>> */
function httpPageEdits(): array
{
    return [
        'append' => [],
        'replace_section' => ['section' => 'Setup'],
        'replace_text' => ['find' => 'Old text'],
    ];
}

it('changes only the requested part and records the change in BookStack', function (string $format): void {
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $field = $format === 'markdown' ? 'markdown' : 'raw_html';
    foreach (httpPageEdits() as $action => $fields) {
        $page = httpSectionPage($format);
        $id = Json::int($page, 'id');
        $source = Json::string($page, $field);
        $response = Mcp::callTool($token, 'bookstack_pages_' . $action, $fields + [
            'id' => $id, 'revision_count' => 1, 'changelog' => 'Change setup', 'content' => 'New text',
        ]);
        expect(Json::int(Mcp::result($response), 'structuredContent.revision_count'))->toBe(2);
        expect($response->body)->not->toContain('Before');
        expect($response->body)->not->toContain('After');
        $after = Fixtures::get()->nativeReadAs('writer', 'pages/' . $id)->json();
        $revision = Database::rows('page_revisions', ['page_id' => $id, 'revision_number' => 2]);
        expect(Json::get($after, 'editor'))->toBe(Json::get($page, 'editor'))
            ->and(Json::get($revision, '0.changelog'))->toBe('Change setup')
            ->and(Json::string($after, $field))->toContain('{{@999999}}', 'New text');
        expectPageEdit($action, $source, Json::string($after, $field), $format);
    }
})->with(['html', 'markdown']);

function expectPageEdit(string $action, string $before, string $after, string $format): void
{
    if ($action === 'append') {
        expect(str_starts_with($after, $before))->toBeTrue();
    } elseif ($action === 'replace_text') {
        expect($after)->toBe(str_replace('Old text', 'New text', $before));
    } else {
        $start = $format === 'html' ? '</h2>' : '## **Setup**';
        $end = $format === 'html' ? '<h2' : '## End';
        expect(str_starts_with($after, explode($start, $before)[0] . $start))->toBeTrue()
            ->and(str_ends_with($after, substr($before, (int) strrpos($before, $end))))->toBeTrue();
        expect($after)->not->toContain('Old text');
        expect($after)->not->toContain('More');
    }
}

it('edits HTML without Markdown source under the default Markdown editor', function (string $action): void {
    $previous = Database::rows('settings', ['setting_key' => 'app-editor'])[0]['value'] ?? null;
    Database::setting('app-editor', 'markdown');

    try {
        $fixtures = Fixtures::get();
        $created = $fixtures->nativeAs('writer', 'POST', 'pages', [
            'book_id' => $fixtures->bookId(), 'name' => 'HTML only',
            'html' => '<h2>Setup</h2><p>Old text</p><h2>End</h2><p>After</p>',
        ]);
        checkHtmlPageEdit($action, Json::int($created->json(), 'id'));
    } finally {
        Database::setting('app-editor', is_string($previous) ? $previous : null);
    }
})->with(array_keys(httpPageEdits()));

function checkHtmlPageEdit(string $action, int $id): void
{
    $fixtures = Fixtures::get();
    $page = $fixtures->nativeReadAs('writer', 'pages/' . $id)->json();
    $revision = Json::int($page, 'revision_count');
    $html = Json::string($page, 'raw_html');
    expect(Json::get($page, 'editor'))->toBe('markdown')
        ->and(Json::get($page, 'markdown'))->toBe('')
        ->and($html)->toContain('Old text', 'After');

    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $response = Mcp::callTool($token, 'bookstack_pages_' . $action, httpPageEdits()[$action] + [
        'id' => $id, 'revision_count' => $revision, 'changelog' => 'Edit HTML', 'content' => 'New text',
    ]);
    $after = $fixtures->nativeReadAs('writer', 'pages/' . $id)->json();
    $changed = Json::string($after, 'raw_html');
    if ($action === 'append') {
        expect($changed)->toStartWith($html . '<p')->toEndWith('>New text</p>');
    } else {
        expectPageEdit($action, $html, $changed, 'html');
    }
    expect($changed)->toContain('New text')
        ->and(Json::get($after, 'editor'))->toBe('markdown')
        ->and(Json::get($after, 'markdown'))->toBe('')
        ->and(Json::int($after, 'revision_count'))->toBe($revision + 1)
        ->and(Json::int(Mcp::result($response), 'structuredContent.revision_count'))->toBe($revision + 1);
}

it('refuses stale edits without a revision', function (): void {
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $page = httpSectionPage('markdown');
    $id = Json::int($page, 'id');
    $fixtures = Fixtures::get();
    $fixtures->nativeAs('second', 'PUT', 'pages/' . $id, ['markdown' => "## Setup\n\nOld text twice twice"]);
    $args = ['id' => $id, 'changelog' => 'Refused', 'content' => 'New text'];
    foreach (httpPageEdits() as $action => $fields) {
        $reply = Mcp::result(Mcp::callTool($token, 'bookstack_pages_' . $action, $args + $fields + ['revision_count' => 1]));
        expect(Json::get($reply, 'isError'))->toBeTrue()
            ->and(Json::string($reply, 'content.0.text'))->toContain('revision');
    }

    $after = $fixtures->nativeReadAs('writer', 'pages/' . $id)->json();
    expect(Json::int($after, 'revision_count'))->toBe(2)
        ->and(Json::string($after, 'markdown'))->toBe("## Setup\n\nOld text twice twice");
});

it('requires write consent and page update rights for every partial edit', function (string $account, string $scope): void {
    $token = OAuth::token($account, $scope)->accessToken;
    $page = httpSectionPage('html');
    $id = Json::int($page, 'id');
    foreach (httpPageEdits() as $action => $fields) {
        $response = Mcp::callTool($token, 'bookstack_pages_' . $action, $fields + [
            'id' => $id, 'revision_count' => 1, 'changelog' => 'Refused', 'content' => 'New text',
        ]);
        if ($scope === OAuth::READ) {
            expect($response->status)->toBe(403);
        } else {
            expect(Json::string(Mcp::result($response), 'content.0.text'))->toContain('HTTP 403');
        }
    }

    $after = Fixtures::get()->nativeReadAs('writer', 'pages/' . $id)->json();
    expect(Json::int($after, 'revision_count'))->toBe(1)
        ->and(Json::get($after, 'raw_html'))->toBe(Json::get($page, 'raw_html'));
})->with([['reader', OAuth::WRITE], ['writer', OAuth::READ]]);

it('checks the revision again between the first read and the native update', function (): void {
    $fixtures = Fixtures::get();
    $created = $fixtures->nativeApi('POST', 'pages', [
        'book_id' => $fixtures->bookId(), 'name' => 'Concurrent edit', 'markdown' => 'bsfm-http-concurrent-edit',
    ]);
    $id = Json::int($created->json(), 'id');
    $reply = Mcp::result(Mcp::callTool(OAuth::token('writer', OAuth::WRITE)->accessToken, 'bookstack_pages_append', [
        'id' => $id, 'revision_count' => 1, 'changelog' => 'Refused', 'content' => 'New text',
    ]));

    expect(Json::get($reply, 'isError'))->toBeTrue()
        ->and(Json::string($reply, 'content.0.text'))->toContain('revision')
        ->and(Database::rows('entity_page_data', ['page_id' => $id])[0]['markdown'])->toBe('bsfm-http-concurrent-edit');
});

it('rejects ambiguous headings and missing or repeated text on the original page', function (): void {
    $fixtures = Fixtures::get();
    $source = "## Run\n\nRepeat\n\n~~~\n## Example\n~~~\n\n## Run\n\nRepeat";
    $page = $fixtures->nativeApi('POST', 'pages', [
        'book_id' => $fixtures->bookId(), 'name' => 'Repeated titles', 'markdown' => $source,
    ])->json();
    $id = Json::int($page, 'id');
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $args = ['id' => $id, 'revision_count' => 1, 'content' => 'New text', 'changelog' => 'Change one part'];
    foreach (['missing', 'Repeat', ''] as $find) {
        $reply = Mcp::result(Mcp::callTool($token, 'bookstack_pages_replace_text', $args + ['find' => $find]));
        expect(Json::get($reply, 'isError'))->toBeTrue();
    }
    $reply = Mcp::result(Mcp::callTool($token, 'bookstack_pages_replace_section', $args + ['section' => 'Run']));
    expect(Json::get($reply, 'isError'))->toBeTrue()
        ->and(Database::rows('entity_page_data', ['page_id' => $id])[0]['revision_count'])->toBe(1);

    $outline = Mcp::result(Mcp::callTool($token, 'bookstack_pages_outline', ['id' => $id]));
    $block = Json::string($outline, 'structuredContent.headings.1.id');
    $change = Mcp::result(Mcp::callTool($token, 'bookstack_pages_replace_section', $args + ['section' => $block]));
    expect(Json::int($change, 'structuredContent.revision_count'))->toBe(2)
        ->and(Database::rows('entity_page_data', ['page_id' => $id])[0]['markdown'])->toBe(substr($source, 0, -6) . 'New text');
});

it('keeps a table and fenced code around a multiline Markdown heading', function (): void {
    $fixtures = Fixtures::get();
    $prefix = "| Name | Value |\n| --- | --- |\n| A | B |\n\nFirst\nsteps\n-----";
    $suffix = "## End\n~~~\n## Example\n~~~";
    $page = $fixtures->nativeApi('POST', 'pages', [
        'book_id' => $fixtures->bookId(), 'name' => 'Table and code', 'markdown' => $prefix . "\n\nOld\n\n" . $suffix,
    ])->json();
    $id = Json::int($page, 'id');
    $token = OAuth::token('writer', OAuth::WRITE)->accessToken;
    $outline = Mcp::result(Mcp::callTool($token, 'bookstack_pages_outline', ['id' => $id]));
    $block = Json::string($outline, 'structuredContent.headings.0.id');
    $result = Mcp::result(Mcp::callTool($token, 'bookstack_pages_replace_section', [
        'id' => $id, 'section' => $block, 'revision_count' => 1, 'content' => 'New', 'changelog' => 'Change the steps',
    ]));

    expect(Json::int($result, 'structuredContent.revision_count'))->toBe(2)
        ->and(Database::rows('entity_page_data', ['page_id' => $id])[0]['markdown'])->toBe($prefix . "\n\nNew\n\n" . $suffix);
});

it('saves an image URL or a data URI in inline code in a Markdown section', function (string $content): void {
    $page = httpSectionPage('markdown');
    $id = Json::int($page, 'id');
    $reply = Mcp::result(Mcp::callTool(OAuth::token('writer', OAuth::WRITE)->accessToken, 'bookstack_pages_replace_section', [
        'id' => $id, 'revision_count' => 1, 'changelog' => 'Change setup', 'section' => 'Setup', 'content' => $content,
    ]));

    expect(Json::int($reply, 'structuredContent.revision_count'))->toBe(2)
        ->and(Database::rows('entity_page_data', ['page_id' => $id])[0]['markdown'])
        ->toBe("Before {{@999999}}\n\n## **Setup**\n\n{$content}\n\n## End\n\nAfter");
})->with(['![x](https://example.com/x.png)', '`data:image/png;base64,AAAA`']);

it('appends a link definition that affects only the added text', function (): void {
    $page = httpSectionPage('markdown');
    $id = Json::int($page, 'id');
    $content = "See [docs].\n\n[docs]: https://example.com/";
    $reply = Mcp::result(Mcp::callTool(OAuth::token('writer', OAuth::WRITE)->accessToken, 'bookstack_pages_append', [
        'id' => $id, 'revision_count' => 1, 'changelog' => 'Add link', 'content' => $content,
    ]));

    expect(Json::int($reply, 'structuredContent.revision_count'))->toBe(2)
        ->and(Database::rows('entity_page_data', ['page_id' => $id])[0]['markdown'])
        ->toBe(Json::string($page, 'markdown') . "\n\n" . $content);
});
