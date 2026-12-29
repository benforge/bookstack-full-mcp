<?php

declare(strict_types=1);

use BookStackFullMcp\Tests\Http\Support\Database;
use BookStackFullMcp\Tests\Http\Support\Fixtures;
use BookStackFullMcp\Tests\Http\Support\Json;
use BookStackFullMcp\Tests\Http\Support\Mcp;
use BookStackFullMcp\Tests\Http\Support\OAuth;

/** Creates a page with one HTML or Markdown body and gives its ID. */
function partRefusalPage(string $format, string $body): int
{
    $fixtures = Fixtures::get();
    $created = $fixtures->nativeApi('POST', 'pages', [
        'book_id' => $fixtures->bookId(), 'name' => 'Refusal ' . bin2hex(random_bytes(6)), $format => $body,
    ]);
    expect($created->status)->toBe(200, $created->body);

    return Json::int($created->json(), 'id');
}

/**
 * Calls a page part tool as the writer and gives the text of its refusal.
 *
 * @param array<string, mixed> $arguments
 */
function partRefusal(string $action, array $arguments, string $scope = OAuth::WRITE): string
{
    $reply = Mcp::result(Mcp::callTool(OAuth::token('writer', $scope)->accessToken, 'bookstack_pages_' . $action, $arguments));
    expect(Json::get($reply, 'isError'))->toBeTrue();

    return Json::string($reply, 'content.0.text');
}

/** @return array<string, mixed> */
function partRefusalPageData(int $id): array
{
    return Database::rows('entity_page_data', ['page_id' => $id])[0];
}

it('gives the BookStack refusal when the page cannot be read', function (): void {
    $rest = Fixtures::get()->nativeReadAs('writer', 'pages/999999999');
    expect($rest->status)->toBe(404);

    expect(partRefusal('outline', ['id' => 999999999], OAuth::READ))
        ->toBe(sprintf('BookStack returned HTTP 404: %s', Json::string($rest->json(), 'error.message')));
});

it('refuses an edit with a blank change summary and keeps the page', function (): void {
    $id = partRefusalPage('markdown', 'Old text');

    expect(partRefusal('append', ['id' => $id, 'revision_count' => 1, 'changelog' => " \n ", 'content' => 'New text']))
        ->toBe('Give a change summary.')
        ->and(partRefusalPageData($id))->toMatchArray(['markdown' => 'Old text', 'revision_count' => 1]);
});

it('refuses an HTML text replacement unless one text node contains the text', function (string $find): void {
    $html = '<p>Alpha one</p><p>Beta</p><p>Alpha two</p>';
    $id = partRefusalPage('html', $html);
    $before = partRefusalPageData($id);

    expect(partRefusal('replace_text', [
        'id' => $id, 'revision_count' => 1, 'changelog' => 'Refused', 'find' => $find, 'content' => 'New text',
    ]))->toBe('The text must occur exactly once.')
        ->and(partRefusalPageData($id))->toMatchArray(['html' => $before['html'], 'revision_count' => 1]);
})->with(['in two text nodes' => ['Alpha'], 'in no text node' => ['Gamma']]);

it('refuses a Markdown section edit when raw HTML adds a heading to the outline', function (string $markdown): void {
    $id = partRefusalPage('markdown', $markdown);
    $outline = Mcp::result(Mcp::callTool(OAuth::token('writer', OAuth::READ)->accessToken, 'bookstack_pages_outline', ['id' => $id]));
    expect(array_column(Json::array($outline, 'structuredContent.headings'), 'title'))->toContain('Raw', 'Setup');

    expect(partRefusal('replace_section', [
        'id' => $id, 'revision_count' => 1, 'changelog' => 'Refused', 'section' => 'Setup', 'content' => 'New text',
    ]))->toBe('Cannot replace a section in Markdown that contains raw HTML.')
        ->and(partRefusalPageData($id))->toMatchArray(['markdown' => $markdown, 'revision_count' => 1]);
})->with([
    // The heading in raw HTML is not a block of the page body, so both lists have two headings.
    'a raw heading of another level' => ["<h3>Raw</h3>\n\n<details>\n\n## Inner\n\n</details>\n\n## Setup\n\nOld text"],
    'a raw heading after' => ["## Setup\n\nOld text\n\n<h2>Raw</h2>"],
]);

it('keeps the page when raw HTML hides a Markdown heading from the outline', function (string $title): void {
    $markdown = "<h2>{$title}</h2>\n\n<details>\n\n## Inner\n\n</details>\n\n## Setup\n\nOld text";
    $id = partRefusalPage('markdown', $markdown);
    $outline = Mcp::result(Mcp::callTool(OAuth::token('writer', OAuth::READ)->accessToken, 'bookstack_pages_outline', ['id' => $id]));
    expect(array_column(Json::array($outline, 'structuredContent.headings'), 'title'))->toBe([$title, 'Setup']);

    $reply = Mcp::result(Mcp::callTool(OAuth::token('writer', OAuth::WRITE)->accessToken, 'bookstack_pages_replace_section', [
        'id' => $id, 'revision_count' => 1, 'changelog' => 'Replace section', 'section' => $title, 'content' => 'New text',
    ]));
    $after = partRefusalPageData($id);
    expect([$after['markdown'], $after['revision_count']])->toBe([$markdown, 1])
        ->and(Json::get($reply, 'isError'))->toBeTrue()
        ->and(Json::string($reply, 'content.0.text'))->toBe('Cannot replace a section in Markdown that contains raw HTML.');
})->with(['Raw', 'Inner']);

it('refuses a section edit on a Markdown page with inline HTML', function (): void {
    $markdown = "## Setup\n\nUse <kbd>Enter</kbd>.";
    $id = partRefusalPage('markdown', $markdown);

    expect(partRefusal('replace_section', [
        'id' => $id, 'revision_count' => 1, 'changelog' => 'Refused', 'section' => 'Setup', 'content' => 'New text',
    ]))->toBe('Cannot replace a section in Markdown that contains raw HTML.')
        ->and(partRefusalPageData($id))->toMatchArray(['markdown' => $markdown, 'revision_count' => 1]);
});

it('refuses to read parts of stored HTML that BookStack did not format', function (string $action, ?string $section): void {
    // The test theme stores a self-closing line break for this marker, as a theme can.
    $id = partRefusalPage('html', '<p>bsfm-http-unformatted-store<br>Line</p><h2>Setup</h2><p>Old text</p>');
    expect(partRefusalPageData($id)['html'])->toContain('<br/>');

    $arguments = $section === null ? ['id' => $id] : ['id' => $id, 'section' => $section];

    expect(partRefusal($action, $arguments, OAuth::READ))->toBe('Cannot locate the stored blocks safely.');
})->with(['outline' => ['outline', null], 'read_section' => ['read_section', 'Setup']]);

it('gives the BookStack refusal when the page goes between the two reads of an edit', function (): void {
    // The test theme deletes this marked page on the second internal read of the request.
    $id = partRefusalPage('markdown', 'bsfm-http-concurrent-delete');

    try {
        expect(partRefusal('append', ['id' => $id, 'revision_count' => 1, 'changelog' => 'Refused', 'content' => 'New text']))
            ->toStartWith('BookStack returned HTTP 404: ')
            ->and(Database::rows('entities', ['id' => $id, 'type' => 'page'])[0]['deleted_at'])->not->toBeNull()
            ->and(partRefusalPageData($id))->toMatchArray(['markdown' => 'bsfm-http-concurrent-delete', 'revision_count' => 1]);
    } finally {
        Database::pdo()->prepare('UPDATE `' . Fixtures::get()->database()['prefix'] . 'entities` SET deleted_at = NULL WHERE id = ? AND type = ?')
            ->execute([$id, 'page']);
    }
});

it('keeps the Markdown and revision when a section edit changes another block', function (string $markdown, string $section, string $content): void {
    $id = partRefusalPage('markdown', $markdown);
    $reply = Mcp::result(Mcp::callTool(OAuth::token('writer', OAuth::WRITE)->accessToken, 'bookstack_pages_replace_section', [
        'id' => $id, 'revision_count' => 1, 'changelog' => 'Replace section', 'section' => $section, 'content' => $content,
    ]));
    $after = partRefusalPageData($id);

    expect([$after['markdown'], $after['revision_count']])->toBe([$markdown, 1])
        ->and(Json::get($reply, 'isError'))->toBeTrue()
        ->and(Json::string($reply, 'content.0.text'))->toBe('The new text would change the page outside the section.');
})->with([
    'unclosed code fence' => ["## Intro\n\nOld\n\n## Setup\n\nSteps\n\n## Next\n\nEnd", 'Intro', "```php\ndraft"],
    'unclosed HTML comment' => ["## Intro\n\nOld\n\n## Setup\n\nSteps\n\n## Next\n\nEnd", 'Intro', '<!-- draft'],
    'link added before' => ["## Intro\n\nSee [docs].\n\n## Setup\n\nOld", 'Setup', '[docs]: https://example.com/'],
    'link added after' => ["## Intro\n\nOld\n\n## Next\n\nSee [docs].", 'Intro', '[docs]: https://example.com/'],
    'link removed after' => ["## Intro\n\n[docs]: https://example.com/\n\n## Next\n\nSee [docs].", 'Intro', 'New text'],
]);

it('refuses raw HTML in the replacement text of a Markdown section', function (): void {
    $markdown = "## Setup\n\nOld text";
    $id = partRefusalPage('markdown', $markdown);

    expect(partRefusal('replace_section', [
        'id' => $id, 'revision_count' => 1, 'changelog' => 'Refused', 'section' => 'Setup', 'content' => 'Use <kbd>Enter</kbd>.',
    ]))->toBe('Cannot replace a section in Markdown that contains raw HTML.')
        ->and(partRefusalPageData($id))->toMatchArray(['markdown' => $markdown, 'revision_count' => 1]);
});

it('keeps the Markdown and revision when a partial edit creates a base64 image', function (string $action, string $next, string $content, array $fields): void {
    /** @var array{section?: string, find?: string} $fields */
    $markdown = "## Intro\n\n![x](old.png)\n\n## Next\n\n" . $next;
    $id = partRefusalPage('markdown', $markdown);
    $reply = Mcp::result(Mcp::callTool(OAuth::token('second', OAuth::WRITE)->accessToken, 'bookstack_pages_' . $action, $fields + [
        'id' => $id, 'revision_count' => 1, 'changelog' => 'Add image', 'content' => $content,
    ]));
    $after = partRefusalPageData($id);

    expect([$after['markdown'], $after['revision_count']])->toBe([$markdown, 1])
        ->and(Json::get($reply, 'isError'))->toBeTrue()
        ->and(Json::string($reply, 'content.0.text'))->toBe('Cannot save a partial edit with a base64 image. Add the image to the page gallery and use its URL, or edit the whole page.');
})->with([
    'section with a prefix in inline code' => ['replace_section', 'Inline: `data:image/png;base64,iVBORw0KGgo=`', '![x](data:image/png;base64,)', ['section' => 'Intro']],
    'section with the same URI in a code block' => ['replace_section', "~~~css\nbackground: url(data:image/gif;base64,R0lGODlhAQABAAAAACw=)\n~~~", '![dot](data:image/gif;base64,R0lGODlhAQABAAAAACw=)', ['section' => 'Intro']],
    'append' => ['append', 'Inline: `data:image/png;base64,iVBORw0KGgo=`', '![x](data:image/png;base64,)', []],
    'image without a second occurrence' => ['append', 'End', '![x](data:image/png;base64,AAAA)', []],
    'text that completes an image' => ['replace_text', 'Inline: `data:image/png;base64,iVBORw0KGgo=`', 'data:image/png;base64,', ['find' => 'old.png']],
]);

it('refuses a section edit when the stored outline differs from the Markdown headings', function (string $markdown): void {
    $id = partRefusalPage('markdown', "## Setup\n\nOld text");
    Database::pdo()->prepare('UPDATE `' . Fixtures::get()->database()['prefix'] . 'entity_page_data` SET markdown = ? WHERE page_id = ?')
        ->execute([$markdown, $id]);

    expect(partRefusal('replace_section', [
        'id' => $id, 'revision_count' => 1, 'changelog' => 'Refused', 'section' => 'Setup', 'content' => 'New text',
    ]))->toBe('The Markdown headings differ from the outline.')
        ->and(partRefusalPageData($id))->toMatchArray(['markdown' => $markdown, 'revision_count' => 1]);
})->with(['missing heading' => 'Old text', 'different level' => "### Setup\n\nOld text"]);

it('refuses a section edit when the theme adds a heading without a source line', function (): void {
    $markdown = "bsfm-http-theme-heading\n\n## Setup\n\nOld text";
    $id = partRefusalPage('markdown', $markdown);
    expect(partRefusalPageData($id)['html'])->toContain('Theme heading');

    expect(partRefusal('replace_section', [
        'id' => $id, 'revision_count' => 1, 'changelog' => 'Refused', 'section' => 'Setup', 'content' => 'New text',
    ]))->toBe('Cannot locate the Markdown heading safely.')
        ->and(partRefusalPageData($id))->toMatchArray(['markdown' => $markdown, 'revision_count' => 1]);
});

it('refuses an append with a definition when the theme adds a block without a source line', function (): void {
    $markdown = "bsfm-http-theme-heading\n\nSee [docs].";
    $id = partRefusalPage('markdown', $markdown);
    expect(partRefusalPageData($id)['html'])->toContain('Theme heading');

    expect(partRefusal('append', [
        'id' => $id, 'revision_count' => 1, 'changelog' => 'Refused', 'content' => '[docs]: https://example.com/',
    ]))->toBe('Cannot locate the Markdown block safely.')
        ->and(partRefusalPageData($id))->toMatchArray(['markdown' => $markdown, 'revision_count' => 1]);
});

it('keeps the Markdown and revision when an append would turn earlier text into a link', function (): void {
    $markdown = "## Intro\n\nSee [docs].\n\n## Setup\n\nOld text";
    $id = partRefusalPage('markdown', $markdown);

    expect(partRefusal('append', [
        'id' => $id, 'revision_count' => 1, 'changelog' => 'Add link', 'content' => '[docs]: https://example.com/',
    ]))->toBe('The new text would change the existing page content.')
        ->and(partRefusalPageData($id))->toMatchArray(['markdown' => $markdown, 'revision_count' => 1]);
});
