<?php

declare(strict_types=1);

use BookStackFullMcp\BookStack\GatewayResult;
use BookStackFullMcp\BookStack\PageSource;
use BookStackFullMcp\Tools\PageAction;

it('keeps the Markdown editor when appending to an empty Markdown page', function (): void {
    $source = PageSource::from(new GatewayResult(200, [
        'draft' => false, 'revision_count' => 1, 'editor' => 'markdown', 'raw_html' => '', 'markdown' => '',
    ]));

    expect($source->edit(PageAction::Append, '**First**', '', ''))->toBe(['markdown' => '**First**']);
});

it('refuses a replacement that BookStack would save as an empty page', function (): void {
    $source = PageSource::from(new GatewayResult(200, [
        'draft' => false, 'revision_count' => 1, 'editor' => 'markdown', 'raw_html' => '<p>One</p>', 'markdown' => 'One',
    ]));

    expect(fn (): array => $source->edit(PageAction::ReplaceText, '0', '', 'One'))->toThrow(DomainException::class);
});
