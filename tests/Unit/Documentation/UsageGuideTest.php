<?php

declare(strict_types=1);

it('keeps API syntax out of the usage guide', function (string $marker): void {
    $path = dirname(__DIR__, 3) . '/docs/guide/use.md';
    expect(is_file($path))->toBeTrue('The usage guide must exist.');
    expect((string) file_get_contents($path))->not->toMatch($marker);
})->with([
    'tool name' => '/\bbookstack_\w*/i',
    'JSON fence' => '/^\h*(?:`{3,}|~{3,})\h*json\b/im',
    'ID marker' => '/\b(?:ID|[A-Z]+(?:_[A-Z]+)*_ID)\b/',
    'search filter' => '/\{[a-z][\w-]*\s*:[^}]*\}/i',
    'search tag' => '/\[[^\]\n]+=[^\]\n]+\](?!\()/',
    'search operator' => '/(?:^|\s)[+-]"[^"\n]+"/m',
]);
