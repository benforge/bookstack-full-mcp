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

it('shows how to work with comments and warns about permanent deletion', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    expect($guide)->toMatch('/^## .*comment/im')
        ->toMatch('/reply to .*comment/i')
        ->toMatch('/archive .*comment/i')
        ->toMatch('/permanently deletes comments/i');
});

it('shows how to set a cover image and add images to a page, with their limits', function (): void {
    $guide = (string) file_get_contents(dirname(__DIR__, 3) . '/docs/guide/use.md');
    expect($guide)->toMatch('/^## .*image/im')
        ->toMatch('/cover image of the .* book/i')
        ->toMatch('/remove the cover image/i')
        ->toMatch('/cover images have the same size limits as \[attached files\]\(#attach-files-and-links\)/i')
        ->toMatch('/permission to create images/i')
        ->toMatch('/removes an image above its upload limit/i');
});
