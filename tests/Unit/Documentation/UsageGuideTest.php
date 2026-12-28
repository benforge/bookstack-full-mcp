<?php

declare(strict_types=1);

it('keeps API syntax out of the user guide', function (string $page, string $marker): void {
    $path = dirname(__DIR__, 3) . '/docs/guide/' . $page;
    expect(is_file($path))->toBeTrue("The guide page {$page} must exist.");
    expect((string) file_get_contents($path))->not->toMatch($marker);
})->with(['use.md', 'troubleshoot.md'])->with([
    'tool name' => '/\bbookstack_\w*/i',
    'JSON fence' => '/^\h*(?:`{3,}|~{3,})\h*json\b/im',
    'ID marker' => '/\b(?:ids?|\w+_id)\b/i',
    'search filter' => '/\{[a-z][\w-]*\s*:[^}]*\}/i',
    'search tag' => '/\[[^\]\n]+=[^\]\n]+\](?!\()/',
    'search operator' => '/(?:^|\s)[+-]"[^"\n]+"/m',
]);

it('shows how to read and change part of a page and handle a conflict', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    expect(strtolower($guide))->toContain('outline', 'inside another block', 'section', 'append', 'replace', 'exactly once', 'read the page again', 'markdown source', 'plain text');
});

it('shows how to work with comments and warns about permanent deletion', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    expect($guide)->toMatch('/^## .*comment/im')
        ->toMatch('/reply to .*comment/i')
        ->toMatch('/archive .*comment/i')
        ->toMatch('/permanently deletes comments/i');
});

it('explains gallery images, drawings, the transfer limit and permanent deletion', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    expect($guide)->toMatch('/^## .*image/im')
        ->toContain('draw.io')
        ->toMatch('/image.{0,80}1,048,576 bytes/i')
        ->toMatch('/permanently deletes the image/i');
});

it('explains which image URLs work and shows how to read one before adding a drawing', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    $images = explode('## Export', explode('## Use images and drawings', $guide)[1])[0];
    expect(strtolower($images))->toContain('page', 'book', 'shelf', 'cover', 'avatar', 'logo')
        ->toMatch('/show .*https:\/\/.*\/uploads\/images\//')
        ->toMatch('/[^\n]+\.\n\n```text\nadd network/');
});
